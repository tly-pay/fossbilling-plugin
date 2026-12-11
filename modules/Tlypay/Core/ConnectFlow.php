<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

/**
 * Account authorization with PKCE, kept in the administrator's FOSSBilling session.
 *
 * Start saves a proof-bound pending state for the packaged connection TTL and returns the consent
 * page URL. The callback exchanges the returned code server-to-server, installs the credentials and
 * yields a non-sensitive result code. Starting again supersedes the previous pending state, so an
 * old window cannot finish against a newer attempt. A failure that another attempt with the same
 * proof may fix keeps the state for Retry; a rejected authorization drops it.
 */
final class ConnectFlow
{
    public const SESSION_KEY = 'tlypay_connect';
    public const WINDOW_NAME = 'tlypay-fb-connect';
    public const CHANNEL = 'tlypay-fb-connect';
    public const STORAGE_KEY = 'tlypay-fb-connect-result';
    public const RESULT_TYPE = 'tlypay-fb-connect-result';

    /** @var callable(string): callable(string, string, array<string, string>, ?string): array{status: int, body: string} */
    private $transportFactory;

    /**
     * @param array<string, mixed> $session The administrator's session storage.
     * @param callable(string): callable|null $transportFactory Test transport factory.
     */
    public function __construct(
        private ConnectionRepository $connections,
        private ConnectionService $service,
        private array &$session,
        ?callable $transportFactory = null
    ) {
        $this->transportFactory = $transportFactory ?? static fn(string $origin): callable => new CurlTransport($origin);
    }

    /**
     * Saves a new pending authorization and returns the consent page URL.
     *
     * @throws ConnectionError `connection_unavailable`, `https_required` or `currency_mismatch`.
     */
    public function start(int $adminId, string $systemUrl, ?string $currency, bool $popup, int $now): string
    {
        $console = ReleaseConfig::consoleOrigin();
        $ttl = ReleaseConfig::connectionTtlSecs();
        if ($console === null || $ttl === null || !ReleaseConfig::complete()) {
            throw new ConnectionError('connection_unavailable');
        }
        try {
            $webhookUrl = StoreConnection::callbackUrlForSystemUrl($systemUrl);
            $returnUrl = StoreConnection::connectReturnUrlForSystemUrl($systemUrl);
        } catch (\InvalidArgumentException) {
            throw new ConnectionError('https_required');
        }
        if ($currency === null) {
            throw new ConnectionError('currency_mismatch');
        }
        $state = self::randomToken();
        $verifier = self::randomToken();
        $this->session[self::SESSION_KEY] = [
            'state' => $state,
            'verifier' => $verifier,
            'admin_id' => $adminId,
            'site' => Settings::site(),
            'api_origin' => ReleaseConfig::apiOrigin(),
            'widget_origin' => ReleaseConfig::widgetOrigin(),
            'generation' => (int) Settings::get()->generation,
            'expires_at' => $now + $ttl,
            'popup' => $popup,
        ];
        $stored = $this->connections->getStored();
        return $console . '/connect/' . PublicApi::PLATFORM . '?' . http_build_query([
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'redirect_uri' => $returnUrl,
            'webhook_url' => $webhookUrl,
            'currency' => $currency,
            'bound_store_id' => (string) ($stored->store_id ?? ''),
        ]);
    }

    /**
     * Finishes the authorization the consent page returned to. Without a pending authorization the
     * window it ran in is unknown (popup null): the callback lets the browser decide.
     *
     * @return array{result: string, retry: string, popup: bool|null}
     */
    public function complete(int $adminId, mixed $state, mixed $code, string $systemUrl, ?string $currency, int $now): array
    {
        $pending = $this->pending($adminId, $state, $now);
        if ($pending === null) {
            return self::outcome('connection_expired', '', null);
        }
        $popup = (bool) $pending['popup'];
        $code = is_string($code) ? $code : '';
        if ($code === '' ) {
            $this->clear();
            return self::outcome('connection_cancelled', '', $popup);
        }
        if (preg_match('/\Apca1\.[A-Za-z0-9._-]{1,512}\z/D', $code) !== 1) {
            $this->clear();
            return self::outcome('invalid_response', '', $popup);
        }
        if (isset($pending['code']) && !hash_equals((string) $pending['code'], $code)) {
            return self::outcome('connection_expired', '', $popup);
        }
        $pending['code'] = $code;
        $this->session[self::SESSION_KEY] = $pending;
        return $this->exchangeAndInstall($pending, $systemUrl, $currency);
    }

    /**
     * Repeats the exchange or validation with the same proof after a failure worth retrying.
     *
     * @return array{result: string, retry: string, popup: bool}
     */
    public function retry(int $adminId, mixed $state, string $systemUrl, ?string $currency, int $now): array
    {
        $pending = $this->pending($adminId, $state, $now);
        if ($pending === null || !isset($pending['code'])) {
            return self::outcome('connection_expired');
        }
        return $this->exchangeAndInstall($pending, $systemUrl, $currency);
    }

    /** Drops any pending authorization, for example on Disconnect. */
    public function clear(): void
    {
        unset($this->session[self::SESSION_KEY]);
    }

    /**
     * Whether a failure is worth another attempt with the same proof: a lost response, an outage or
     * a validation failure the merchant can correct in TLY Pay. A rejected authorization or binding
     * is final.
     */
    public static function retryable(ConnectionError $e): bool
    {
        if (str_starts_with($e->publicCode, 'platform_')
            || in_array($e->publicCode, ['unauthorized', 'forbidden', 'not_found', 'invalid_response'], true)) {
            return false;
        }
        if (!$e->retryable && $e->httpStatus !== null && $e->httpStatus >= 400 && $e->httpStatus < 500) {
            return false;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $pending
     * @return array{result: string, retry: string, popup: bool}
     */
    private function exchangeAndInstall(array $pending, string $systemUrl, ?string $currency): array
    {
        $popup = (bool) $pending['popup'];
        if (($pending['retry_at'] ?? 0) > time()) {
            return self::outcome('upstream_unavailable', (string) $pending['state'], $popup);
        }
        try {
            if (!isset($pending['credentials'])) {
                $origin = $pending['api_origin'];
                $stored = $this->connections->getStored();
                try {
                    $pending['credentials'] = (new PublicApi(($this->transportFactory)($origin), null))->exchangeConnection(
                        (string) $pending['code'],
                        (string) $pending['verifier'],
                        StoreConnection::connectReturnUrlForSystemUrl($systemUrl),
                        $stored?->api_origin === $origin ? (string) $stored->api_key : ''
                    );
                } catch (\Throwable $e) {
                    throw ConnectionError::fromApi($e);
                }
                $this->session[self::SESSION_KEY] = $pending;
            }
            if ($currency === null) {
                throw new ConnectionError('currency_mismatch');
            }
            $this->service->install($pending['credentials'], $systemUrl, $currency, $pending['generation'],
                $pending['api_origin'], $pending['widget_origin']);
        } catch (ConnectionError $e) {
            if ($e->retryAfterSecs !== null) {
                $pending['retry_at'] = time() + min(3600, $e->retryAfterSecs);
                $this->session[self::SESSION_KEY] = $pending;
            }
            if (!self::retryable($e)) {
                $this->clear();
                return self::outcome($e->publicCode, '', $popup);
            }
            return self::outcome($e->publicCode, (string) $pending['state'], $popup);
        }
        $this->clear();
        return self::outcome('saved', '', $popup);
    }

    /**
     * The pending state when it belongs to this administrator and has not expired.
     *
     * @return array<string, mixed>|null
     */
    private function pending(int $adminId, mixed $state, int $now): ?array
    {
        $pending = $this->session[self::SESSION_KEY] ?? null;
        if (!is_string($state) || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $state) !== 1 || !is_array($pending)
            || !hash_equals((string) ($pending['state'] ?? ''), $state)
            || ($pending['site'] ?? null) !== Settings::site() || ($pending['generation'] ?? null) !== (int) Settings::get()->generation
            || ($pending['admin_id'] ?? null) !== $adminId || (int) ($pending['expires_at'] ?? 0) <= $now) {
            return null;
        }
        return $pending;
    }

    /** @return array{result: string, retry: string, popup: bool|null} */
    private static function outcome(string $result, string $retry = '', ?bool $popup = false): array
    {
        return ['result' => $result, 'retry' => $retry, 'popup' => $popup];
    }

    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
