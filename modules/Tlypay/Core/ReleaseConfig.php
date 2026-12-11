<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

/**
 * Reads the public release constants that packaging writes in the extension directory. Each value
 * is validated on its own and fails closed: a missing or invalid value is null, and the installation
 * is complete only when all nine are valid. The three origin accessors return the origins of the site
 * chosen under Settings > Advanced: the packaged origins for Standard, the packaged `test_*` origins
 * (from the fixed `release/test-site.json`) for Test. The source contains no site hostnames.
 */
final class ReleaseConfig
{
    private const WIDGET_SCRIPT_PATH = '/widget/crypto-pay.js';

    /** Inclusive ranges of the integer constants. */
    private const INTEGERS = [
        'connection_ttl_secs' => [60, 3600],
        'payment_recovery_delay_secs' => [30, 86400],
        'widget_action_timeout_secs' => [5, 120],
    ];

    private const ORIGINS = [
        'api_origin', 'console_origin', 'widget_origin', 'test_api_origin', 'test_console_origin', 'test_widget_origin',
    ];

    public static function file(): string
    {
        return dirname(__DIR__) . '/release-config.php';
    }

    /** Public API Origin of every server-side request. */
    public static function apiOrigin(?string $file = null): ?string
    {
        return self::siteOrigin('api_origin', $file);
    }

    /** TLY Pay app Origin: connection consent page and Payment links. */
    public static function consoleOrigin(?string $file = null): ?string
    {
        return self::siteOrigin('console_origin', $file);
    }

    /** Checkout Origin of the Widget script and the Hosted page. */
    public static function widgetOrigin(?string $file = null): ?string
    {
        return self::siteOrigin('widget_origin', $file);
    }

    /** The fixed Widget script URL, or null for an incomplete installation. */
    public static function widgetScriptUrl(?string $file = null): ?string
    {
        $origin = self::widgetOrigin($file);
        return $origin === null ? null : $origin . self::WIDGET_SCRIPT_PATH;
    }

    /** Lifetime of a pending account connection from the start of authorization. */
    public static function connectionTtlSecs(?string $file = null): ?int
    {
        return self::integer('connection_ttl_secs', $file);
    }

    /** Age after which cron replays an unbound Payment creation intent. */
    public static function paymentRecoveryDelaySecs(?string $file = null): ?int
    {
        return self::integer('payment_recovery_delay_secs', $file);
    }

    /** Deadline for each Widget launcher step: script load and open. */
    public static function widgetActionTimeoutSecs(?string $file = null): ?int
    {
        return self::integer('widget_action_timeout_secs', $file);
    }

    /** True only when every constant is present and valid; packaging uses this as its gate. */
    public static function complete(?string $file = null): bool
    {
        if (count(self::values($file)) !== count(self::ORIGINS) + count(self::INTEGERS)) {
            return false;
        }
        foreach (self::ORIGINS as $key) {
            if (self::origin(self::values($file)[$key] ?? null) === null) {
                return false;
            }
        }
        foreach (array_keys(self::INTEGERS) as $key) {
            if (self::integer($key, $file) === null) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, mixed> */
    private static function values(?string $file): array
    {
        $file ??= self::file();
        if (!is_file($file)) {
            return [];
        }
        $values = require $file;
        return is_array($values) ? $values : [];
    }

    /**
     * The release origin selected in the gateway settings.
     */
    private static function siteOrigin(string $key, ?string $file): ?string
    {
        $test = Settings::site() === 'test';
        return self::origin(self::values($file)[($test ? 'test_' : '') . $key] ?? null);
    }

    private static function integer(string $key, ?string $file): ?int
    {
        $value = self::values($file)[$key] ?? null;
        [$min, $max] = self::INTEGERS[$key];
        return is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    /**
     * The single Origin rule: `https://` plus a lowercase DNS name of at least two labels whose last
     * label starts with a letter, so IP forms such as 127.1 or 0x7f.1 and trailing dots are rejected.
     */
    public static function origin(mixed $value): ?string
    {
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (!is_string($value) || strlen($value) > 261
            || preg_match('#\Ahttps://(?:' . $label . '\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z#D', $value) !== 1) {
            return null;
        }
        return $value;
    }
}
