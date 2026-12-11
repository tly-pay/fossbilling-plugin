<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

/**
 * This installation's `client_ref`, sent with every Payment and used to tell its Webhooks apart from
 * those of other sites on the same Store. Module activation creates it in
 * the connection row, which disconnect and upgrades preserve.
 */
final class ClientRef
{
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\Afb_[0-9a-z]{20}\z/D', $value) === 1;
    }

    public static function generate(): string
    {
        $value = 'fb_';
        for ($i = 0; $i < 20; ++$i) {
            $value .= self::ALPHABET[random_int(0, 35)];
        }
        return $value;
    }

    /** Returns the saved installation identity. */
    public static function find(): ?string
    {
        $connection = (new ConnectionRepository)->getStored();
        if ($connection === null) {
            return null;
        }
        if (!self::valid($connection->client_ref ?? null)) {
            throw new \RuntimeException('Saved client_ref is invalid');
        }
        return $connection->client_ref;
    }
}
