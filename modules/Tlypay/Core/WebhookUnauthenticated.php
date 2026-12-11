<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;

/**
 * A delivery whose signature or timestamp does not verify. It is answered with 401, which TLY Pay
 * retries, because a reconnect rotates the Secret and backfill may arrive before it is saved here.
 */
final class WebhookUnauthenticated extends InvalidArgumentException
{
}
