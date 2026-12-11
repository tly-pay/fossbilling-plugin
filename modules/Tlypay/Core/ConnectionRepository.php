<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;

/**
 * Persists the single Store connection of this installation. The row is created on module
 * activation and never deleted: Disconnect clears the credentials, the Store binding and the
 * readiness facts but keeps this installation's `client_ref`, which every Payment carries.
 */
final class ConnectionRepository
{
    public const SLOT = 1;
    public const PRICING_ERRORS = ['currency_mismatch', 'fiat_required'];
    private const TABLE = 'tlypay_connection';

    /** Columns a connection check or installation may write; everything else is fixed per row. */
    private const WRITABLE = [
        'store_id', 'api_origin', 'widget_origin', 'api_key', 'webhook_url', 'endpoint_id',
        'secret_current', 'secret_pending', 'display_name', 'store_status', 'currency', 'source_decimals',
        'merchant_domain', 'payments_ready', 'payment_assets', 'ready', 'last_err', 'validated_at',
        'next_check_at',
    ];

    /** Fields Disconnect resets; `client_ref` and the Origins of the packaged release stay. */
    private const CLEARED = [
        'store_id' => '', 'api_key' => '', 'webhook_url' => '', 'endpoint_id' => null,
        'secret_current' => null, 'secret_pending' => null, 'display_name' => '', 'store_status' => '',
        'currency' => '', 'source_decimals' => null, 'merchant_domain' => '', 'payments_ready' => false,
        'payment_assets' => null, 'ready' => false, 'last_err' => '', 'validated_at' => null,
        'next_check_at' => null,
    ];

    public function getStored(): ?object
    {
        return self::decryptRow(Host::row('SELECT * FROM tlypay_connection WHERE id = 1'));
    }

    /** Whether credentials are saved, whatever their current readiness. */
    public function configured(): bool
    {
        $connection = $this->getStored();
        return $connection !== null && $connection->api_key !== '';
    }

    /**
     * The validated connection whose last check succeeded or failed only transiently, bound to the
     * packaged Origins. Only a definitive rejection clears `ready`.
     */
    public function getReady(): ?object
    {
        $connection = $this->getStored();
        return $connection !== null && (bool) $connection->ready ? self::usable($connection) : null;
    }

    /**
     * The connection that Payments already created through it keep using: the ready connection, or one
     * that the last check withdrew because the Store no longer prices in the site's fiat currency.
     * A Payment keeps the currency it was created in, so settlement,
     * recovery and reopening an unpaid Payment go on; only new Payments need a ready connection.
     */
    public function getBound(): ?object
    {
        return self::bound($this->getStored());
    }

    private static function bound(?object $connection): ?object
    {
        if ($connection === null || (!$connection->ready && $connection->last_err !== 'upstream_unavailable'
            && !in_array($connection->last_err, self::PRICING_ERRORS, true))) {
            return null;
        }
        return self::usable($connection);
    }

    /** An existing Payment can still be read with its Store key while notifications need reauthorization. */
    public function getForExistingPayment(): ?object
    {
        $connection = $this->getStored();
        if ($connection && in_array($connection->last_err, ['webhook_endpoint_mismatch', 'platform_webhook_mismatch'], true)) {
            return self::usable($connection);
        }
        return self::bound($connection);
    }

    /**
     * Whether new Payments may be created: the connection is ready, the Store has a verified wallet
     * (`payments_ready`) and the release constants of the payment entry points are complete.
     */
    public function paymentsReady(): bool
    {
        $connection = $this->getReady();
        return $connection !== null && (bool) $connection->payments_ready && ReleaseConfig::complete();
    }

    /** Whether an unpaid Payment created earlier can be reopened: as paymentsReady() on the bound connection. */
    public function openPaymentsReady(): bool
    {
        $connection = $this->getBound();
        return $connection !== null && (bool) $connection->payments_ready && ReleaseConfig::complete();
    }

    private static function usable(object $connection): ?object
    {
        if ($connection->api_key === ''
            || !Contract::webhookEndpointId($connection->endpoint_id)
            || !Contract::webhookSecret($connection->secret_current)
            || $connection->api_origin !== ReleaseConfig::apiOrigin()
            || $connection->widget_origin !== ReleaseConfig::widgetOrigin()) {
            return null;
        }
        return $connection;
    }

    /**
     * Webhook intake accepts the current and the pending Secret, because TLY Pay signs with a rotated
     * Secret as soon as the rotation is confirmed. Returns the connection and its signing Secrets.
     *
     * @return array{0: object, 1: list<string>}|null
     */
    public function getReceivable(): ?array
    {
        $connection = $this->getStored();
        if ($connection === null || !Contract::webhookEndpointId($connection->endpoint_id)
            || $connection->api_origin !== ReleaseConfig::apiOrigin()
            || $connection->widget_origin !== ReleaseConfig::widgetOrigin()) {
            return null;
        }
        $secrets = [];
        foreach ([$connection->secret_current, $connection->secret_pending] as $secret) {
            if ($secret === null || $secret === '') {
                continue;
            }
            if (!Contract::webhookSecret($secret)) {
                return null;
            }
            $secrets[] = $secret;
        }
        return $secrets === [] ? null : [$connection, $secrets];
    }

    /**
     * Payable assets of the connected Store as `GET /v1/store` last reported them.
     *
     * @return list<array{symbol: string, name: string, networks: list<string>}>
     */
    public function paymentAssets(): array
    {
        $json = Host::db()->fetchOne('SELECT payment_assets FROM tlypay_connection WHERE id = 1');
        return is_string($json) ? Contract::paymentAssets(json_decode($json, true, 8)) ?? [] : [];
    }

    /**
     * Writes connection fields under the installation row lock. When `$expected` is given, the write is skipped (false) if the credentials or the
     * binding changed meanwhile, so a slow check never overwrites a replacement connection.
     *
     * @param array<string, mixed> $fields Writable columns; `payment_assets` as a list.
     */
    public function save(array $fields, ?object $expected = null): bool
    {
        $unknown = array_diff(array_keys($fields), self::WRITABLE);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown connection field: ' . implode(', ', $unknown));
        }
        if (array_key_exists('payment_assets', $fields) && is_array($fields['payment_assets'])) {
            $fields['payment_assets'] = json_encode($fields['payment_assets'], JSON_THROW_ON_ERROR);
        }
        foreach (['payments_ready', 'ready'] as $flag) {
            if (array_key_exists($flag, $fields)) {
                $fields[$flag] = $fields[$flag] ? 1 : 0;
            }
        }
        return Host::db()->transactional(static function () use ($fields, $expected): bool {
            $current = Host::row('SELECT * FROM tlypay_connection WHERE id = 1 FOR UPDATE');
            if ($expected !== null && ($current === null || (int) $current->revision !== (int) $expected->revision)) {
                return false;
            }
            foreach (['api_key', 'secret_current', 'secret_pending'] as $key) {
                if (isset($fields[$key]) && $fields[$key] !== '') {
                    $fields[$key] = Host::$di['crypt']->encrypt($fields[$key]);
                }
            }
            $fields['revision'] = (int) ($current->revision ?? 0) + 1;
            $now = gmdate('Y-m-d H:i:s');
            if ($current === null) {
                throw new \RuntimeException('Activate the TLY Pay module before connecting.');
            }
            Host::db()->update(self::TABLE, $fields + ['updated_at' => $now], ['id' => self::SLOT]);
            return true;
        });
    }

    /** Forgets the credentials, the Store binding and the readiness facts; keeps the `client_ref`. */
    public function disconnect(): void
    {
        if ($this->getStored() === null) {
            return;
        }
        $this->save(self::CLEARED);
    }

    private static function decryptRow(?object $row): ?object
    {
        if ($row !== null) {
            foreach (['api_key', 'secret_current', 'secret_pending'] as $key) {
                if ($row->$key !== null && $row->$key !== '') {
                    $row->$key = Host::$di['crypt']->decrypt($row->$key);
                }
            }
        }
        return $row;
    }
}
