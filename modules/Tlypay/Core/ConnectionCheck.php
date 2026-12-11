<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use JsonException;


/**
 * Answer to TLY Pay's signed connection check.
 *
 * TLY Pay sends one signed `endpoint.ping` to the Webhook URL when the account connects. The module
 * answers with its facts and an acknowledgment keyed with the Secret that verified the request, which
 * proves that this module, not a cache or a security page, answered. Nothing is stored.
 */
final class ConnectionCheck
{
    public const EVENT_TYPE = 'endpoint.ping';
    public const ACK_HEADER = 'X-TLY-Webhook-Ack';
    /** Platform id of the connection registry. */
    public const PLATFORM = 'fossbilling';

    /** Validates an authenticated `endpoint.ping` envelope and returns the Endpoint it names. */
    public static function endpoint(string $body, string $eventId): string
    {
        try {
            $event = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid connection check JSON', 0, $e);
        }
        if (!is_array($event)
            || !Contract::hasFields($event, ['schema_version', 'event_id', 'event_type', 'occurred_at', 'data'])
            || $event['schema_version'] !== '1' || $event['event_type'] !== self::EVENT_TYPE
            || $event['event_id'] !== $eventId || !Contract::timestamp($event['occurred_at'])
            || !is_array($event['data']) || !is_string($event['data']['webhook_endpoint_id'] ?? null)) {
            throw new InvalidArgumentException('Invalid connection check envelope');
        }
        return $event['data']['webhook_endpoint_id'];
    }

    /** The exact answer body of this installation. */
    public static function answer(string $eventId): string
    {
        $gateway = Settings::gateway();
        return self::body($eventId, Version::NUMBER, \FOSSBilling\Version::VERSION, (bool) $gateway?->enabled && (bool) $gateway->allow_single);
    }

    /** Encodes `{"event_id","platform","plugin_version","platform_version","gateway_enabled"}`. */
    public static function body(string $eventId, string $pluginVersion, string $platformVersion, bool $gatewayEnabled): string
    {
        return json_encode([
            'event_id' => $eventId,
            'platform' => self::PLATFORM,
            'plugin_version' => $pluginVersion,
            'platform_version' => $platformVersion,
            'gateway_enabled' => $gatewayEnabled,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * `v1=` and the lowercase hex HMAC-SHA256 over `<request timestamp>.<event id>.<exact answer body>`,
     * keyed with the Secret that verified the request.
     */
    public static function ack(string $secret, string $timestamp, string $eventId, string $body): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $eventId . '.' . $body, $secret);
    }

}
