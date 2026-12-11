<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;

/** Validates the public Payment and Webhook facts used by the FOSSBilling gateway. */
final class Contract
{
    private const STATUSES = [
        'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
    ];

    public static function paymentId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\Ac[0-9a-z]{20}o\z/D', $value) === 1;
    }

    public static function eventId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\Ae[0-9a-z]{20}v\z/D', $value) === 1;
    }

    public static function webhookEndpointId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\Aw[0-9a-z]{16}e\z/D', $value) === 1;
    }

    public static function webhookSecret(mixed $value): bool
    {
        return is_string($value) && strlen($value) >= 32 && strlen($value) <= 256
            && preg_match('/\Awhsec_[A-Za-z0-9_-]+\z/D', $value) === 1;
    }

    public static function sourceAmount(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        $expected = match ($value['kind'] ?? null) {
            'fiat' => ['kind', 'currency', 'amount_raw', 'decimals'],
            'crypto' => ['kind', 'pricing_ref', 'amount_raw', 'decimals'],
            default => null,
        };
        if ($expected === null || !self::hasFields($value, $expected)) {
            return false;
        }
        $ref = $value['kind'] === 'fiat' ? $value['currency'] : $value['pricing_ref'];
        return is_string($ref) && $ref !== ''
            && is_string($value['amount_raw'])
            && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value['amount_raw']) === 1
            && is_int($value['decimals']) && $value['decimals'] >= 0;
    }

    /**
     * Validates the Store view and normalizes its `payment_assets` list.
     *
     * @return array<string, mixed>
     */
    public static function storeView(mixed $value): array
    {
        if (!is_array($value) || !self::hasFields($value, [
            'store_id', 'display_name', 'primary_source', 'merchant_site_registrable_domain', 'status',
            'payments_ready', 'payment_assets',
        ]) || !is_bool($value['payments_ready'])
            || ($assets = self::paymentAssets($value['payment_assets'])) === null
            || !is_string($value['store_id'])
            || preg_match('/\As[0-9a-z]{16}t\z/D', $value['store_id']) !== 1
            || !is_string($value['display_name']) || $value['display_name'] === ''
            || !is_array($value['primary_source'])
            || !self::hasFields($value['primary_source'], ['kind', 'ref', 'decimals'])
            || !is_string($value['primary_source']['kind'])
            || !in_array($value['primary_source']['kind'], ['fiat', 'crypto'], true)
            || !is_string($value['primary_source']['ref']) || $value['primary_source']['ref'] === ''
            || !is_int($value['primary_source']['decimals']) || $value['primary_source']['decimals'] < 0
            || ($value['merchant_site_registrable_domain'] !== null
                && (!is_string($value['merchant_site_registrable_domain'])
                    || $value['merchant_site_registrable_domain'] === ''))
            || !is_string($value['status'])) {
            throw new InvalidArgumentException('Invalid Store view');
        }
        $value['payment_assets'] = $assets;
        return $value;
    }

    /**
     * The exact `payment_assets` list of the Store Contract, or null when its shape is wrong. Every
     * entry needs a non-empty `symbol`, a `name` and a `networks` list of strings; unknown keys are
     * dropped. An empty list is valid and means no asset is payable yet.
     *
     * @return list<array{symbol: string, name: string, networks: list<string>}>|null
     */
    public static function paymentAssets(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $assets = [];
        foreach ($value as $asset) {
            if (!is_array($asset) || !is_string($asset['symbol'] ?? null) || $asset['symbol'] === ''
                || !is_string($asset['name'] ?? null)
                || !is_array($asset['networks'] ?? null) || !array_is_list($asset['networks'])) {
                return null;
            }
            foreach ($asset['networks'] as $network) {
                if (!is_string($network)) {
                    return null;
                }
            }
            $assets[] = ['symbol' => $asset['symbol'], 'name' => $asset['name'], 'networks' => $asset['networks']];
        }
        return $assets;
    }

    /** @return array<string, mixed> */
    public static function paymentView(mixed $value, string $expectedPaymentId): array
    {
        $fields = [
            'payment_id', 'order_ref', 'status', 'status_version', 'source_amount',
            'created_at', 'activated_at', 'payment_expires_at', 'updated_at',
        ];
        if (!is_array($value) || !self::hasFields($value, $fields)
            || !self::paymentId($expectedPaymentId) || $value['payment_id'] !== $expectedPaymentId
            || !self::optionalClientRef($value)
            || ($value['order_ref'] !== null && !is_string($value['order_ref']))
            || !self::statusVersion($value['status'], $value['status_version'])
            || !self::sourceAmount($value['source_amount'])
            || !self::timestamp($value['created_at'])
            || ($value['activated_at'] !== null && !self::timestamp($value['activated_at']))
            || !self::timestamp($value['payment_expires_at'])
            || !self::timestamp($value['updated_at'])) {
            throw new InvalidArgumentException('Invalid authoritative Payment view');
        }
        return $value;
    }

    public static function statusVersion(mixed $status, mixed $version): bool
    {
        return is_string($status) && in_array($status, self::STATUSES, true)
            && is_int($version) && $version >= 1;
    }

    public static function timestamp(mixed $value): bool
    {
        if (!is_string($value) || preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:Z|([+-])(\d{2}):(\d{2}))\z/D',
            $value,
            $parts
        ) !== 1) {
            return false;
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59
            && (!isset($parts[8]) || ((int) $parts[8] <= 23 && (int) $parts[9] <= 59));
    }

    /** A `client_ref` is optional, and string or null when present; foreign shapes are not ours to judge. */
    public static function optionalClientRef(array $value): bool
    {
        return !array_key_exists('client_ref', $value)
            || $value['client_ref'] === null || is_string($value['client_ref']);
    }

    /**
     * Required fields must exist; unknown additional fields are ignored for forward compatibility.
     *
     * @param array<mixed> $value @param list<string> $fields
     */
    public static function hasFields(array $value, array $fields): bool
    {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Exact shape for request bytes this module persisted itself.
     *
     * @param array<mixed> $value @param list<string> $fields
     */
    public static function exactFields(array $value, array $fields): bool
    {
        $keys = array_keys($value);
        sort($keys);
        sort($fields);
        return $keys === $fields;
    }
}
