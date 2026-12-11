<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use RuntimeException;

/** Durable, bounded Webhook delivery inbox; raw signed bodies are never retained. */
final class EventRepository
{
    public function get(int $id): ?object
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid Webhook delivery');
        }
        return Host::row('SELECT * FROM tlypay_events WHERE id = ?', [$id]);
    }

    /**
     * Saves a delivery once. Returns null, keeping the saved delivery, when its Event ID is already
     * saved with other content: a permanent anomaly that TLY Pay must not retry.
     *
     * @param array<string, mixed> $event Verified SignedEvent envelope.
     */
    public function record(array $event, string $bodyDigest, bool $mismatch = false): ?object
    {
        $eventId = $event['event_id'] ?? null;
        $data = $event['data'] ?? null;
        if (!Contract::eventId($eventId) || !is_array($data)
            || !Contract::paymentId($data['payment_id'] ?? null)
            || !Contract::statusVersion($data['status'] ?? null, $data['status_version'] ?? null)
            || preg_match('/\A[0-9a-f]{64}\z/D', $bodyDigest) !== 1) {
            throw new InvalidArgumentException('Invalid verified Webhook event');
        }
        $now = gmdate('Y-m-d H:i:s');
        $fields = [
            'event_id' => $eventId,
            'payment_id' => $data['payment_id'],
            'body_digest' => $bodyDigest,
            'signed_status' => $data['status'],
            'signed_status_version' => $data['status_version'],
            'processing_state' => $mismatch ? 'processed' : 'pending',
            'attempt_count' => 0,
            'received_at' => $now,
            'retry_at' => $now,
            'lease_at' => null,
            'lease_token' => null,
            'processed_at' => $mismatch ? $now : null,
            'outcome' => $mismatch ? 'manual_review' : null,
            'last_err_code' => null,
        ];
        try {
            Host::db()->insert('tlypay_events', $fields);
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            // Competing deliveries compare the original digest below.
        }
        $saved = Host::row('SELECT * FROM tlypay_events WHERE event_id = ?', [$eventId]);
        if ($saved === null) {
            throw new RuntimeException('Webhook delivery was not saved');
        }
        if ($saved->payment_id !== $data['payment_id'] || !hash_equals((string) $saved->body_digest, $bodyDigest)
            || $saved->signed_status !== $data['status'] || (int) $saved->signed_status_version !== $data['status_version']) {
            Host::db()->update('tlypay_events', ['conflict' => 1], ['id' => $saved->id]);
            return null;
        }
        return $saved;
    }

    /** @return list<object> */
    public function due(int $limit): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('Invalid Webhook batch size');
        }
        $now = gmdate('Y-m-d H:i:s');
        return Host::rows("SELECT * FROM tlypay_events WHERE
            (processing_state = 'pending' AND retry_at <= ?) OR
            (processing_state = 'processing' AND lease_at <= ?)
            ORDER BY retry_at, id LIMIT $limit", [$now, Host::now(-300)]);
    }

    public function claim(int $id): ?string
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid Webhook delivery');
        }
        return Host::db()->transactional(static function () use ($id): ?string {
            $row = Host::row('SELECT * FROM tlypay_events WHERE id = ? FOR UPDATE', [$id]);
            if ($row === null || ($row->processing_state !== 'pending' && $row->processing_state !== 'processing')) {
                return null;
            }
            $now = time();
            if ($row->processing_state === 'pending' && strtotime($row->retry_at . ' UTC') > $now) {
                return null;
            }
            if ($row->processing_state === 'processing'
                && ($row->lease_at === null || strtotime($row->lease_at . ' UTC') > $now - 300)) {
                return null;
            }
            $leaseToken = bin2hex(random_bytes(16));
            Host::db()->update('tlypay_events', [
                'processing_state' => 'processing',
                'attempt_count' => (int) $row->attempt_count + 1,
                'lease_at' => gmdate('Y-m-d H:i:s', $now),
                'lease_token' => $leaseToken,
            ], ['id' => $id]);
            return $leaseToken;
        });
    }

    public function complete(int $id, string $leaseToken, string $outcome): void
    {
        if ($id < 1 || preg_match('/\A[0-9a-f]{32}\z/D', $leaseToken) !== 1
            || !in_array($outcome, ['synchronized', 'manual_review'], true)) {
            throw new InvalidArgumentException('Invalid Webhook outcome');
        }
        $updated = Host::db()->update('tlypay_events', [
                'processing_state' => 'processed',
                'outcome' => $outcome,
                'last_err_code' => null,
                'lease_at' => null,
                'lease_token' => null,
                'processed_at' => gmdate('Y-m-d H:i:s'),
            ], ['id' => $id, 'processing_state' => 'processing', 'lease_token' => $leaseToken]);
        if ($updated !== 1) {
            throw new RuntimeException('Webhook delivery is not claimed');
        }
    }

    public function retry(int $id, string $leaseToken, string $errCode, int $delaySecs): void
    {
        if ($id < 1 || preg_match('/\A[0-9a-f]{32}\z/D', $leaseToken) !== 1
            || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $errCode) !== 1
            || $delaySecs < 1 || $delaySecs > 3600) {
            throw new InvalidArgumentException('Invalid Webhook retry');
        }
        $updated = Host::db()->update('tlypay_events', [
                'processing_state' => 'pending',
                'last_err_code' => $errCode,
                'retry_at' => gmdate('Y-m-d H:i:s', time() + $delaySecs),
                'lease_at' => null,
                'lease_token' => null,
            ], ['id' => $id, 'processing_state' => 'processing', 'lease_token' => $leaseToken]);
        if ($updated !== 1) {
            throw new RuntimeException('Webhook delivery is not claimed');
        }
    }
}
