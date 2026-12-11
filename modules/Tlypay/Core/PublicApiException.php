<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use RuntimeException;

/**
 * A non-2xx Public API response with its HTTP status as code, the bounded `err` identifier and the
 * announced `Retry-After` delay.
 */
final class PublicApiException extends RuntimeException
{
    public function __construct(int $status, public readonly ?string $err, public readonly ?int $retryAfterSecs = null)
    {
        parent::__construct('Public API request failed', $status);
    }

    /** @param mixed $response Transport result. */
    public static function fromResponse(mixed $response): self
    {
        $status = is_array($response) && is_int($response['status'] ?? null) ? $response['status'] : 0;
        $body = is_array($response) && is_string($response['body'] ?? null) && strlen($response['body']) <= 65536
            ? json_decode($response['body'], true, 8) : null;
        $err = is_array($body) && is_string($body['err'] ?? null)
            && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $body['err']) === 1 ? $body['err'] : null;
        $retryAfter = is_array($response) ? $response['retry_after_secs'] ?? null : null;
        return new self($status, $err, is_int($retryAfter) && $retryAfter >= 0 ? $retryAfter : null);
    }
}
