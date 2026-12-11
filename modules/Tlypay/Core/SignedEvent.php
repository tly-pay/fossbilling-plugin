<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use JsonException;

/** Verifies exact Webhook bytes before decoding any untrusted event data. */
final class SignedEvent
{
    public const PAYMENT_UPDATED = 'payment.updated';
    private const MAX_BODY_BYTES = 65536;

    /**
     * Checks size, headers, timestamp and signature without decoding the body and returns the one
     * Secret that verified the request, which also keys the answer to a connection check.
     *
     * @param array<string, string> $headers Lowercase, single-valued HTTP headers.
     * @param list<string> $secrets Current and pending Endpoint secrets.
     */
    public static function authenticate(string $body, array $headers, array $secrets, int $now, int $toleranceSecs): string
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES
            || ($headers['content-type'] ?? '') !== 'application/json'
            || count($secrets) < 1 || count($secrets) > 2
            || !Contract::eventId($headers['x-tly-webhook-id'] ?? null)) {
            throw new InvalidArgumentException('Invalid Webhook request');
        }
        $timestamp = $headers['x-tly-webhook-timestamp'] ?? '';
        $signature = $headers['x-tly-webhook-signature'] ?? '';
        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $timestamp) !== 1
            || preg_match('/\Av1=[0-9a-f]{64}\z/D', $signature) !== 1
            || $toleranceSecs < 0 || strlen($timestamp) > 19
            || abs($now - (int) $timestamp) > $toleranceSecs) {
            throw new WebhookUnauthenticated('Invalid Webhook signature headers');
        }

        $matched = [];
        foreach (array_unique($secrets) as $secret) {
            if ($secret !== '' && hash_equals(substr($signature, 3), hash_hmac('sha256', $timestamp . '.' . $body, $secret))) {
                $matched[] = $secret;
            }
        }
        if (count($matched) !== 1) {
            throw new WebhookUnauthenticated('Invalid Webhook signature');
        }
        return $matched[0];
    }

    /** Event type of an authenticated body, or null when it has none. */
    public static function type(string $body): ?string
    {
        try {
            $event = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($event) && is_string($event['event_type'] ?? null) ? $event['event_type'] : null;
    }

    /**
     * Validates the envelope and Payment data of an authenticated `payment.updated` body.
     *
     * @param array<string, string> $headers Lowercase, single-valued HTTP headers.
     * @return array<string, mixed>
     */
    public static function envelope(string $body, array $headers): array
    {
        try {
            $event = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid Webhook JSON', 0, $e);
        }
        if (!is_array($event)
            || !Contract::hasFields($event, ['schema_version', 'event_id', 'event_type', 'occurred_at', 'data'])
            || $event['schema_version'] !== '1' || $event['event_type'] !== self::PAYMENT_UPDATED
            || $event['event_id'] !== ($headers['x-tly-webhook-id'] ?? null)
            || !is_array($event['data']) || !Contract::paymentId($event['data']['payment_id'] ?? null)
            || !Contract::optionalClientRef($event['data']) || !is_int($event['data']['status_version'] ?? null)
            || $event['data']['status_version'] < 1) {
            throw new InvalidArgumentException('Invalid Webhook envelope');
        }
        return $event;
    }

    public static function validatePayment(array $event): void
    {
        $data = $event['data'];
        if (!Contract::timestamp($event['occurred_at']) || !Contract::hasFields($data, [
            'payment_id', 'order_ref', 'status', 'status_version', 'source_amount',
            'created_at', 'payment_expires_at', 'updated_at',
        ]) || !Contract::optionalClientRef($data) || !Contract::paymentId($data['payment_id'])
            || ($data['order_ref'] !== null && !is_string($data['order_ref']))
            || !Contract::statusVersion($data['status'], $data['status_version'])
            || !Contract::sourceAmount($data['source_amount'])
            || !Contract::timestamp($data['created_at'])
            || !Contract::timestamp($data['payment_expires_at'])
            || !Contract::timestamp($data['updated_at'])) {
            throw new InvalidArgumentException('Invalid Webhook Payment data');
        }
    }
}
