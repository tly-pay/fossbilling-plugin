<?php

namespace Box\Mod\Tlypay\Core;

final class Feedback
{
    public static function message(string $code): string
    {
        return match ($code) {
            'saved' => 'Your TLY Pay store is connected.',
            'connection_expired' => 'This connection request expired. Start the connection again.',
            'connection_cancelled' => 'Connection was cancelled.',
            'currency_mismatch', 'platform_currency_mismatch' => 'Match the default invoice currency to the pricing currency of your store.',
            'https_required' => 'Set your billing site address to HTTPS on port 443.',
            'unauthorized', 'forbidden', 'store_inactive', 'platform_store_inactive' => 'Check your TLY Pay account and reconnect an active store.',
            'unavailable', 'upstream_unavailable' => 'TLY Pay is temporarily unavailable. The scheduler will check again.',
            'webhook_endpoint_mismatch' => 'Payment notifications for this website were not found in TLY Pay. Reconnect TLY Pay to restore them.',
            'platform_webhook_mismatch' => 'In TLY Pay, open Integrations > Webhooks and enable payment notifications for this website. Then reconnect TLY Pay.',
            'invalid_webhook_binding' => 'Reconnect your store to repair the notification endpoint.',
            default => 'The connection needs attention. Check the selected site and try connecting again.',
        };
    }
}
