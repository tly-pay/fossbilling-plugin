<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;

/** Validates that the configured FOSSBilling site and invoice use the bound Store, and derives the site URLs. */
final class StoreConnection
{
    private const WEBHOOK_PATH = '/tlypay/webhook';
    private const CONNECT_RETURN_PATH = '/tlypay/connect/return';

    /**
     * Validates the Store view, its status and the site URL, without the Store's pricing currency: an
     * existing attempt keeps the currency and precision it was created in.
     *
     * @param array<string, mixed> $store
     */
    public static function activeSite(array $store, string $systemUrl): void
    {
        Contract::storeView($store);
        self::callbackUrlForSystemUrl($systemUrl);
        if ($store['status'] !== 'active') {
            throw new InvalidArgumentException('Store is inactive');
        }
        $url = parse_url($systemUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)) {
            throw new InvalidArgumentException('Store connection is not ready for this invoice');
        }
    }

    /**
     * The precision of a new Payment: the Store must currently price in the invoice currency.
     *
     * @param array<string, mixed> $store
     */
    public static function sourceDecimals(array $store, string $systemUrl, string $currency): int
    {
        self::activeSite($store, $systemUrl);
        if ($store['primary_source']['ref'] !== $currency) {
            throw new InvalidArgumentException('Store connection is not ready for this invoice');
        }
        if ($store['primary_source']['kind'] !== 'fiat') {
            throw new InvalidArgumentException('Store primary source is not fiat');
        }
        if ($store['primary_source']['decimals'] > 18) {
            throw new InvalidArgumentException('Store currency precision is unsupported');
        }
        return $store['primary_source']['decimals'];
    }

    /** The checkout Origin of this site, sent with an embedded attempt. */
    public static function siteOrigin(string $systemUrl): string
    {
        $host = parse_url($systemUrl, PHP_URL_HOST);
        if (!is_string($host)) {
            throw new InvalidArgumentException('Invalid FOSSBilling site Origin');
        }
        return 'https://' . strtolower(rtrim($host, '.'));
    }

    /** Normalize an explicit default port while retaining the host-generated invoice path. */
    public static function invoiceReturn(string $site, string $invoiceUrl): string
    {
        $url = parse_url($invoiceUrl);
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || !isset($url['host'], $url['path'])
            || isset($url['user']) || isset($url['pass']) || isset($url['fragment']) || isset($url['query'])
            || ($url['port'] ?? 443) !== 443 || str_contains($url['path'], '\\')) {
            throw new InvalidArgumentException('Invalid invoice return URL');
        }
        $return = 'https://' . strtolower(rtrim($url['host'], '.')) . $url['path'];
        if (!str_starts_with($return, self::siteBase($site) . '/')) {
            throw new InvalidArgumentException('Invoice return URL belongs to another billing site');
        }
        return $return;
    }

    /** The exact Webhook URL of this site, registered with TLY Pay when the account connects. */
    public static function callbackUrlForSystemUrl(string $systemUrl): string
    {
        return self::siteBase($systemUrl) . self::WEBHOOK_PATH;
    }

    /** The exact connection callback this site registers with the consent page. */
    public static function connectReturnUrlForSystemUrl(string $systemUrl): string
    {
        return self::siteBase($systemUrl) . self::CONNECT_RETURN_PATH;
    }

    /** The canonical `https://host[/path]` of a public HTTPS application URL without a trailing slash. */
    public static function siteBase(string $systemUrl): string
    {
        $url = parse_url($systemUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)) {
            throw new InvalidArgumentException('Invalid FOSSBilling application URL');
        }
        $path = parse_url($systemUrl, PHP_URL_PATH);
        if ($path !== null && (!is_string($path) || str_contains($path, '..')
            || str_contains($path, '//') || str_contains($path, '%'))) {
            throw new InvalidArgumentException('Invalid FOSSBilling installation path');
        }
        return 'https://' . strtolower(rtrim($url['host'], '.')) . rtrim($path ?? '', '/');
    }

}
