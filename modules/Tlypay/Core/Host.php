<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use Doctrine\DBAL\Connection;
use Pimple\Container;

final class Host
{
    public static Container $di;

    public static function db(): Connection
    {
        return self::$di['dbal'];
    }

    public static function service(string $name, string $sub = ''): object
    {
        return (self::$di['mod_service'])($name, $sub);
    }

    public static function currency(): ?string
    {
        return self::service('currency')->getCurrencyRepository()->findDefault()?->getCode();
    }

    public static function row(string $sql, array $params = []): ?object
    {
        $row = self::db()->fetchAssociative($sql, $params);
        return $row === false ? null : (object) $row;
    }

    public static function rows(string $sql, array $params = []): array
    {
        return array_map(static fn ($row) => (object) $row, self::db()->fetchAllAssociative($sql, $params));
    }

    public static function now(int $delay = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $delay);
    }

    public static function lockClient(int $client, callable $work): mixed
    {
        $name = 'fb:credit_payment:client:' . $client;
        if ((int) self::db()->fetchOne('SELECT GET_LOCK(?, 10)', [$name]) !== 1) {
            throw new \RuntimeException('Another invoice payment is still processing.');
        }
        try {
            return $work();
        } finally {
            self::db()->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public static function staff(): int
    {
        $admin = self::$di['loggedin_admin'];
        self::service('staff')->checkPermissionsAndThrowException('tlypay', 'manage', null, $admin);
        return (int) $admin->id;
    }
}
