<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use RuntimeException;

/** Builds the exact `<checkout origin>/#payment_id=<id>` Hosted Checkout URL with the packaged Origin. */
final class HostedCheckoutUrl
{
    public static function build(string $paymentId): string
    {
        $origin = ReleaseConfig::widgetOrigin() ?? throw new RuntimeException('Hosted Checkout Origin is unavailable');
        if (!Contract::paymentId($paymentId)) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        return $origin . '/#payment_id=' . rawurlencode($paymentId);
    }
}
