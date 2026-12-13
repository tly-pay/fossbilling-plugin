<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use RuntimeException;

final class Payments
{
    public const TABLE = 'tlypay_payments';
    private const CLOSED = ['expired', 'cancelled', 'paid', 'overpaid'];
    private const CLOSED_WINDOW = 7 * 86400;

    public function __construct(private ConnectionRepository $connections = new ConnectionRepository, private ?\Closure $transport = null) {}

    private function api(object $connection): PublicApi
    {
        return new PublicApi($this->transport ?? new CurlTransport($connection->api_origin), $connection->api_key);
    }

    private function originalConnection(object $intent): object
    {
        $connection = $intent->payment_id === null ? $this->connections->getBound() : $this->connections->getForExistingPayment();
        if (!$connection || $connection->store_id !== $intent->store_id || $connection->api_origin !== $intent->api_origin) {
            if ($connection && $intent->payment_id === null) {
                self::retireForeignCreations((int) $intent->id);
            }
            throw new RuntimeException('Reconnect the original store.');
        }
        return $connection;
    }

    public static function find(int $id, bool $lock = false): object
    {
        return Host::row('SELECT * FROM tlypay_payments WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id])
            ?? throw new RuntimeException('Payment attempt was not found.');
    }

    /** Only a confirmed replacement binding can retire a still-unbound creation. */
    public static function retireForeignCreations(?int $attemptId = null): void
    {
        $sql = "UPDATE tlypay_payments SET creation_err = 'store_changed', due_at = NULL, retry_after = NULL, updated_at = ?
            WHERE payment_id IS NULL AND creation_err IS NULL AND EXISTS (
                SELECT 1 FROM tlypay_connection c WHERE c.id = 1 AND c.api_key <> '' AND c.store_id <> ''
                AND (c.store_id <> tlypay_payments.store_id OR c.api_origin <> tlypay_payments.api_origin))";
        if ($attemptId === null) {
            Host::db()->executeStatement($sql, [Host::now()]);
        } else {
            Host::db()->executeStatement($sql . ' AND id = ?', [Host::now(), $attemptId]);
        }
    }

    public static function matches(object $intent, array $payment): bool
    {
        $source = $payment['source_amount'];
        $body = json_decode($intent->request_json, true, flags: JSON_THROW_ON_ERROR);
        return ($intent->payment_id === null || $intent->payment_id === $payment['payment_id'])
            && $payment['order_ref'] === $intent->order_ref
            && ($payment['client_ref'] ?? $body['client_ref']) === $body['client_ref']
            && $source['kind'] === 'fiat' && $source['currency'] === $intent->currency
            && $source['amount_raw'] === $intent->amount_raw && $source['decimals'] === (int) $intent->source_decimals;
    }

    /** Called only from the host's authorized invoice checkout. */
    public function checkout(int $invoiceId, int $gatewayId): object
    {
        $connection = $this->connections->getBound();
        if (!$connection || !$connection->payments_ready || !ReleaseConfig::complete()
            || StoreConnection::callbackUrlForSystemUrl(SYSTEM_URL) !== $connection->webhook_url) {
            throw new RuntimeException('Store connection is unavailable.');
        }
        // Recover the old attempt before comparing a changed invoice to its original total.
        $latest = Host::row('SELECT * FROM tlypay_payments WHERE invoice_id = ? ORDER BY attempt_no DESC LIMIT 1', [$invoiceId]);
        $store = $latest?->payment_id ? [] : $this->checkoutStore($connection);
        $checked = null;
        if ($latest && !$latest->note && !$latest->credited && !$latest->creation_err
            && !in_array($latest->status, ['expired', 'cancelled'], true)
            && $latest->store_id === $connection->store_id && $latest->api_origin === $connection->api_origin) {
            $checked = $this->synchronize($latest, null, false, true);
        }
        // Only a new attempt needs current pricing. A refresh must still observe a missed
        // cancellation, settlement or deadline expiry before showing the same Payment again.
        if (!$store && (!$checked || in_array($checked->status, ['expired', 'cancelled'], true))) {
            $store = $this->checkoutStore($connection);
        }
        $current = $this->reserve($invoiceId, $gatewayId, $connection, $store);
        if ($checked?->id !== $current->id) {
            $current = $this->reconcile($current);
        }
        if ($current->note || !in_array($current->status, ['open', 'partially_paid'], true)) {
            throw new RuntimeException('Check the current invoice status.');
        }
        $this->originalConnection($current);
        return $current;
    }

    private function checkoutStore(object $connection): array
    {
        $store = $this->api($connection)->getStore();
        if ($store['store_id'] !== $connection->store_id || !$store['payments_ready'] || $store['status'] !== 'active') {
            throw new RuntimeException('Store cannot accept payments.');
        }
        return $store;
    }

    private function reserve(int $invoiceId, int $gatewayId, object $connection, array $store): object
    {
        return Host::db()->transactional(function () use ($invoiceId, $gatewayId, $connection, $store) {
            // Serialize reservation with consent installation so a slow checkout cannot
            // leave an old-store creation intent behind after the new binding is saved.
            Host::db()->fetchOne('SELECT id FROM tlypay_settings WHERE id = 1 LOCK IN SHARE MODE');
            $account = InvoiceAccount::read($invoiceId, true) ?? throw new RuntimeException('Invoice is no longer payable.');
            $bound = $this->connections->getBound();
            if (!$bound || !$bound->payments_ready || $bound->store_id !== $connection->store_id || $bound->api_origin !== $connection->api_origin) {
                throw new RuntimeException('The store connection changed. Reopen this invoice.');
            }
            $connection = $bound;
            $invoice = $account->invoice;
            $gateway = Host::$di['db']->load('PayGateway', $gatewayId);
            if (!$gateway || $gateway->gateway !== 'Tlypaygateway' || !$gateway->enabled || !$gateway->allow_single
                || !in_array($invoice->currency, Host::service('invoice', 'PayGateway')->getAcceptedCurrencies($gateway), true)) {
                throw new RuntimeException('This gateway is unavailable for the invoice currency.');
            }
            $attempts = Host::rows('SELECT * FROM tlypay_payments WHERE invoice_id = ? ORDER BY attempt_no DESC', [$invoiceId]);
            foreach ($attempts as $row) {
                if ($row->note || $row->credited || $row->status === 'review_required') {
                    throw new RuntimeException('Check the current invoice status.');
                }
            }
            foreach ($attempts as $row) {
                if ($row->creation_err || in_array($row->status, ['expired', 'cancelled'], true)) {
                    continue;
                }
                $foreign = $row->store_id !== $connection->store_id || $row->api_origin !== $connection->api_origin;
                if ($foreign && $row->payment_id === null) {
                    self::retireForeignCreations((int) $row->id);
                    continue;
                }
                if ($foreign || !$account->matches($row) || $gatewayId !== (int) $row->gateway_id) {
                    throw new RuntimeException('An earlier payment attempt needs reconciliation.');
                }
                return $row;
            }
            if (!$store || !$connection->ready || $invoice->currency !== Host::currency()) {
                throw new RuntimeException('Store pricing currency does not match the invoice.');
            }
            $decimals = StoreConnection::sourceDecimals($store, SYSTEM_URL, $invoice->currency);
            $amount = InvoiceMoney::toRaw($account->total, $decimals);
            $return = StoreConnection::invoiceReturn(SYSTEM_URL, Host::$di['url']->link('invoice/payment-return'))
                . '?' . http_build_query(['status' => 'ok', 'hash' => $invoice->hash]);
            $body = PaymentIntent::requestJson($account->reference, $invoice->currency, $amount, $connection->client_ref,
                Settings::get()->mode === 'hosted' ? null : StoreConnection::siteOrigin(SYSTEM_URL), $return);
            Host::db()->insert(self::TABLE, [
                'invoice_id' => $invoiceId, 'client_id' => $invoice->client_id, 'gateway_id' => $gatewayId,
                'invoice_digest' => $account->digest, 'order_ref' => $account->reference,
                'attempt_no' => ($attempts[0]->attempt_no ?? 0) + 1, 'store_id' => $connection->store_id,
                'api_origin' => $connection->api_origin, 'console_origin' => ReleaseConfig::consoleOrigin(),
                'currency' => $invoice->currency, 'source_decimals' => $decimals, 'amount_raw' => $amount,
                'request_json' => $body, 'idempotency_key' => bin2hex(random_bytes(32)),
                'created_at' => Host::now(), 'updated_at' => Host::now(), 'due_at' => Host::now(ReleaseConfig::paymentRecoveryDelaySecs()),
            ]);
            return self::find((int) Host::db()->lastInsertId());
        });
    }

    public function reconcile(object $intent, ?object $event = null, bool $associationOnly = false): object
    {
        return $this->synchronize($intent, $event, $associationOnly, false);
    }

    private function synchronize(object $intent, ?object $event, bool $associationOnly, bool $checkout): object
    {
        $intent = self::find((int) $intent->id);
        if ($intent->creation_err) {
            throw new RuntimeException('Payment is waiting for recovery.');
        }
        if ($intent->retry_after && $intent->retry_after > Host::now()) {
            throw new RuntimeException('Payment is waiting for recovery.');
        }
        $api = $this->api($this->originalConnection($intent));
        try {
            $id = $intent->payment_id;
            if ($id === null) {
                try {
                    $id = $api->createPayment($intent->idempotency_key, $intent->request_json)['payment_id'];
                } catch (PublicApiException $e) {
                    if ($e->getCode() >= 400 && $e->getCode() < 500 && !in_array($e->getCode(), [401, 403, 408, 425, 429], true)) {
                        Host::db()->executeStatement('UPDATE tlypay_payments SET creation_err = ?, due_at = NULL WHERE id = ? AND payment_id IS NULL AND creation_err IS NULL',
                            [$e->err ?? 'create_rejected', $intent->id]);
                    }
                    throw $e;
                }
                // Keep the original association even if consent changed during creation.
                Host::db()->executeStatement("UPDATE tlypay_payments
                    SET payment_id = ?, creation_err = NULL, retry_after = NULL, due_at = ?
                    WHERE id = ? AND payment_id IS NULL AND (creation_err IS NULL OR creation_err = 'store_changed')",
                    [$id, Host::now(), $intent->id]);
                $intent = self::find((int) $intent->id);
                if ($intent->payment_id !== $id) {
                    throw new RuntimeException('Conflicting payment association.');
                }
                $api = $this->api($this->originalConnection($intent));
            }
            $payment = $api->getPayment($id);
            if (!self::matches($intent, $payment)) {
                Host::db()->update(self::TABLE, ['note' => 'Payment association mismatch'], ['id' => $intent->id]);
                throw new InvalidArgumentException('Payment association mismatch');
            }
            if ($associationOnly) {
                return $intent;
            }
            if ($event && ($payment['status_version'] < (int) $event->signed_status_version ||
                ($payment['status_version'] === (int) $event->signed_status_version && $payment['status'] !== $event->signed_status
                    && !($event->signed_status === 'open' && $payment['status'] === 'expired')))) {
                throw new RuntimeException('Payment does not yet confirm the notification.');
            }
            if ($payment['status'] === 'open' && !InvoiceAccount::read((int) $intent->invoice_id)?->matches($intent)) {
                try {
                    $payment = $this->api($this->originalConnection($intent))->cancelPayment($id);
                } catch (PublicApiException $e) {
                    if ($e->getCode() !== 409) {
                        throw $e;
                    }
                    $payment = $this->api($this->originalConnection($intent))->getPayment($id);
                }
            }
            // Refreshing an unchanged open Payment must not postpone the next scheduled check.
            // reserve() rechecks the association and invoice under lock before it can be shown.
            if ($checkout && !$intent->retry_after && $intent->status === 'open' && $payment['status'] === 'open'
                && (int) $intent->status_version === $payment['status_version']) {
                return $intent;
            }
            [$result, $justSettled] = Host::lockClient((int) $intent->client_id, fn () => $this->apply($intent, $payment));
            if ($justSettled) {
                InvoiceAccount::finishSettlement($result);
            } elseif ($result->receipt_state === 'pending') {
                InvoiceAccount::notify($result);
            }
            return $result;
        } catch (PublicApiException $e) {
            self::defer($intent, max(ReleaseConfig::paymentRecoveryDelaySecs() ?? 60, $e->retryAfterSecs ?? 0));
            throw $e;
        }
    }

    /** Active attempts and recently closed payments share one cron budget, including pre-upgrade rows. */
    public static function due(): array
    {
        $closed = "'" . implode("','", self::CLOSED) . "'";
        return Host::rows("SELECT * FROM tlypay_payments
            WHERE (due_at <= ? OR (due_at IS NULL AND status IN ($closed) AND updated_at <= ?))
            AND (updated_at >= ? OR status_version = 0 OR status NOT IN ($closed))
            AND (retry_after IS NULL OR retry_after <= ?)
            ORDER BY due_at, id LIMIT 25",
            [Host::now(), Host::now(-3600), Host::now(-self::CLOSED_WINDOW), Host::now()]);
    }

    private static function nextPoll(string $status, string $updatedAt, int $minimum = 0): ?string
    {
        if (!in_array($status, self::CLOSED, true)) {
            return Host::now(max(300, $minimum));
        }
        // While the payment stays closed, updated_at is the first locally verified closure.
        $closedAt = strtotime($updatedAt . ' UTC');
        $now = time();
        $end = $closedAt + self::CLOSED_WINDOW;
        $delay = min(86400, max(3600, $now - $closedAt + 3600));
        if ($now >= $end || $now + $minimum > $end) {
            return null;
        }
        return gmdate('Y-m-d H:i:s', min($end, $now + max($delay, $minimum)));
    }

    public static function defer(object $intent, ?int $retryDelay = null): void
    {
        Host::db()->transactional(static function () use ($intent, $retryDelay) {
            $row = self::find((int) $intent->id, true);
            if ($row->creation_err || ($retryDelay === null && $row->due_at > Host::now())) {
                return;
            }
            $delay = min(86400, $retryDelay ?? 300);
            $due = (int) $row->status_version && in_array($row->status, self::CLOSED, true)
                ? self::nextPoll($row->status, $row->updated_at, $retryDelay === null ? 0 : $delay) : Host::now($delay);
            $fields = ['due_at' => $due];
            if ($retryDelay !== null) {
                $fields['retry_after'] = Host::now($delay);
            }
            Host::db()->update(self::TABLE, $fields, ['id' => $row->id]);
        });
    }

    /** @return array{object, bool} Updated attempt and whether this transaction settled the invoice. */
    private function apply(object $intent, array $payment): array
    {
        return Host::db()->transactional(function () use ($intent, $payment) {
            $account = InvoiceAccount::read((int) $intent->invoice_id, true);
            $row = self::find((int) $intent->id, true);
            if (!self::matches($row, $payment)) {
                throw new InvalidArgumentException('Payment association mismatch');
            }
            $status = $payment['status'];
            $version = $payment['status_version'];
            $deadlineExpiry = $row->status === 'open' && $status === 'expired';
            if ($version < (int) $row->status_version) {
                return [$row, false];
            }
            if ($version === (int) $row->status_version && $status !== $row->status && !$deadlineExpiry) {
                throw new InvalidArgumentException('Conflicting payment version');
            }
            $note = $row->note;
            $closed = ['expired', 'cancelled'];
            $priorFunds = in_array($status, $closed, true) && ($row->status === 'partially_paid'
                || Host::db()->fetchOne("SELECT id FROM tlypay_events WHERE payment_id = ?
                    AND signed_status IN ('partially_paid','paid','overpaid') LIMIT 1", [$row->payment_id]));
            if ($status === 'review_required' || $priorFunds
                || (in_array($row->status, $closed, true) && in_array($status, ['partially_paid', 'paid', 'overpaid'], true))) {
                $note = 'Payment requires manual review';
            }
            $credited = (bool) $row->credited;
            $receipt = $row->receipt_state;
            if (!$credited && !$note && in_array($status, ['paid', 'overpaid', 'partially_paid'], true)) {
                $conflict = Host::db()->fetchOne("SELECT id FROM tlypay_payments WHERE invoice_id = ? AND id <> ?
                    AND (credited = 1 OR note IS NOT NULL OR status IN ('partially_paid','paid','overpaid','review_required')) LIMIT 1",
                    [$row->invoice_id, $row->id]);
                if (!$account?->matches($row) || $conflict) {
                    $note = 'Funds received on a changed or closed invoice';
                } elseif ($account->hasNativePosting()) {
                    $note = 'A native payment or deposit already exists for this invoice. Review both payments.';
                } elseif ($status !== 'partially_paid') {
                    $account->settle($row);
                    $credited = true;
                    $receipt = 'pending';
                }
            }
            if ($credited && $status === 'overpaid') {
                $note = 'Overpayment received. Only the invoice total was applied.';
            }
            $updatedAt = (int) $row->status_version > 0 && in_array($row->status, self::CLOSED, true)
                && in_array($status, self::CLOSED, true) ? $row->updated_at : Host::now();
            Host::db()->update(self::TABLE, [
                'status' => $status, 'status_version' => $version, 'credited' => (int) $credited, 'note' => $note,
                'receipt_state' => $receipt, 'updated_at' => $updatedAt, 'retry_after' => null,
                'due_at' => self::nextPoll($status, $updatedAt),
            ], ['id' => $row->id]);
            return [self::find((int) $row->id), $credited && !$row->credited];
        });
    }
}
