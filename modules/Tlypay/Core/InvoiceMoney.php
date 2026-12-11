<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;

/** Converts the FOSSBilling invoice balance to exact Store source minor units. */
final class InvoiceMoney
{
    public static function fromRaw(string $amountRaw, int $decimals): string
    {
        if ($decimals < 0 || $decimals > 18
            || preg_match('/\A[1-9][0-9]*\z/D', $amountRaw) !== 1) {
            throw new InvalidArgumentException('Invalid frozen invoice amount');
        }
        $padded = str_pad($amountRaw, $decimals + 1, '0', STR_PAD_LEFT);
        if ($decimals === 0) {
            return $padded;
        }
        return substr($padded, 0, -$decimals) . '.' . substr($padded, -$decimals);
    }

    public static function tryToRaw(string $balance, int $decimals): ?string
    {
        try {
            return self::toRaw($balance, $decimals);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function toRaw(string $balance, int $decimals): string
    {
        if ($decimals < 0 || $decimals > 18
            || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.([0-9]+))?\z/D', $balance, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid invoice balance');
        }
        $fraction = rtrim($parts[1] ?? '', '0');
        if (strlen($fraction) > $decimals) {
            throw new InvalidArgumentException('Invoice precision exceeds Store source precision');
        }
        $whole = strstr($balance, '.', true);
        if ($whole === false) {
            $whole = $balance;
        }
        $raw = ltrim($whole . str_pad($fraction, $decimals, '0'), '0');
        if ($raw === '') {
            throw new InvalidArgumentException('Invoice balance must be positive');
        }
        return $raw;
    }
}
