<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use RuntimeException;

/** A connection failure with a stable administrator feedback code and its retry classification. */
final class ConnectionError extends RuntimeException
{
    public function __construct(
        public readonly string $publicCode,
        public readonly bool $retryable = false,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSecs = null
    ) {
        parent::__construct($publicCode);
    }

    /**
     * Classifies a Public API failure. Transport failures and 408/425/429/5xx are transient; other
     * statuses carry the upstream error identifier, or a generic code when none was returned.
     *
     * @param string|null $code Replacement code when the context gives a more specific one.
     */
    public static function fromApi(\Throwable $e, ?string $code = null): self
    {
        if ($e instanceof self) {
            return $e;
        }
        if ($e instanceof PublicApiException) {
            $status = $e->getCode();
            $retryable = $status === 0 || in_array($status, [408, 425, 429], true) || $status >= 500;
            $public = match (true) {
                $status === 401 => 'unauthorized',
                $status === 403 => 'forbidden',
                $status === 404 => 'not_found',
                $retryable => 'upstream_unavailable',
                default => $e->err ?? 'invalid_response',
            };
            return new self($code ?? $public, $retryable, $status === 0 ? null : $status, $e->retryAfterSecs);
        }
        if ($e->getMessage() === 'Public API transport failed') {
            return new self('upstream_unavailable', true);
        }
        if ($e->getMessage() === 'Invalid Store view') {
            return new self('invalid_store_context');
        }
        return new self('invalid_response');
    }
}
