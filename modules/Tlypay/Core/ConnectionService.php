<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;

/**
 * Validates and checks the Store connection without changing the saved one on failure.
 *
 * Installation applies the credentials of an account authorization: the Store is read, the Webhook
 * binding verified and the signing Secrets synchronized before the connection becomes ready. The
 * periodic check repeats the same validation: a definitive rejection (credentials, Store, currency,
 * Webhook binding) withdraws the gateway, a transient failure (transport, 408/425/429/5xx) keeps the
 * stored readiness, records the code for the admin page and asks for an earlier check, honoring
 * `Retry-After`.
 */
final class ConnectionService
{
    public const CHECK_INTERVAL_SECS = 3600;
    private const MIN_EARLY_CHECK_SECS = 30;
    private const MAX_EARLY_CHECK_SECS = 3600;

    /** @var callable(string): callable(string, string, array<string, string>, ?string): array{status: int, body: string} */
    private $transportFactory;

    /** @param callable(string): callable|null $transportFactory Test transport factory. */
    public function __construct(private ConnectionRepository $connections, ?callable $transportFactory = null)
    {
        $this->transportFactory = $transportFactory ?? static fn(string $origin): callable => new CurlTransport($origin);
    }

    /**
     * Installs exchanged credentials: the complete server-authorized set replaces the saved one,
     * including a completed Secret rotation.
     *
     * @param array{api_key: string, webhook_endpoint_id: string, webhook_secret: string, pending_webhook_secret: string} $credentials
     * @throws ConnectionError With the previous configuration kept.
     */
    public function install(array $credentials, string $systemUrl, string $currency, ?int $generation = null,
        ?string $apiOrigin = null, ?string $widgetOrigin = null): void
    {
        $stored = $this->connections->getStored();
        $candidate = self::snapshot($stored);
        $candidate['api_origin'] = $apiOrigin ?? ReleaseConfig::apiOrigin();
        $candidate['widget_origin'] = $widgetOrigin ?? ReleaseConfig::widgetOrigin();
        if ($candidate['api_origin'] !== ReleaseConfig::apiOrigin() || $candidate['widget_origin'] !== ReleaseConfig::widgetOrigin()) {
            throw new ConnectionError('connection_expired', false, 400);
        }
        $candidate['api_key'] = $credentials['api_key'];
        $candidate['endpoint_id'] = $credentials['webhook_endpoint_id'];
        $candidate['secret_current'] = $credentials['webhook_secret'];
        $candidate['secret_pending'] = $credentials['pending_webhook_secret'] === '' ? null : $credentials['pending_webhook_secret'];
        self::validateShapes($candidate);
        $candidate = $this->validate($candidate, $systemUrl, $currency);
        Host::db()->transactional(function () use ($candidate, $stored, $generation) {
            $settings = Settings::get(true);
            if ($generation !== null && (int) $settings->generation !== $generation) {
                throw new ConnectionError('connection_expired', false, 400);
            }
            if (!$this->connections->save($candidate, $stored)) {
                throw new ConnectionError('persistence_failed');
            }
            Payments::retireForeignCreations();
            Settings::save(['bootstrap_context' => null, 'bootstrap_key' => null]);
        });
        $this->synchronize();
    }

    /** Revalidates the saved connection without discarding it; see the class description. */
    public function refresh(string $systemUrl, ?string $currency): void
    {
        $current = $this->connections->getStored();
        if ($current === null || $current->api_key === '' || $current->api_origin !== ReleaseConfig::apiOrigin()) {
            return;
        }
        if ($current->last_err === 'upstream_unavailable' && !$this->checkDue(time())) {
            return;
        }
        $repair = false;
        try {
            if ($currency === null) {
                throw new ConnectionError('currency_mismatch');
            }
            $candidate = self::snapshot($current);
            $url = StoreConnection::callbackUrlForSystemUrl($systemUrl);
            if ($url !== $current->webhook_url || !$candidate['endpoint_id'] || !$candidate['secret_current']) {
                throw new ConnectionError('webhook_endpoint_mismatch');
            }
            $context = hash('sha256', $current->api_origin . '|' . $current->store_id . '|' . $url);
            // A lost bootstrap response can leave the old secret invalid even for an unchanged URL.
            $repair = Settings::get()->bootstrap_context === $context;
            if (!$repair) {
                self::validateShapes($candidate);
                try {
                    $candidate = $this->validate($candidate, $systemUrl, $currency);
                } catch (ConnectionError $e) {
                    if ($e->publicCode !== 'webhook_endpoint_inactive') {
                        throw $e;
                    }
                    $repair = true;
                }
            }
            if ($repair) {
                $this->repairEndpoint($current, $url, $context);
                return;
            }
        } catch (InvalidArgumentException) {
            $this->recordFailedCheck($current, new ConnectionError('https_required'));
            return;
        } catch (ConnectionError $e) {
            $this->recordFailedCheck($current, $e, $repair);
            if (in_array($e->publicCode, ConnectionRepository::PRICING_ERRORS, true)) {
                try {
                    $this->synchronize();
                } catch (ConnectionError) {
                    // Preserve the pricing mismatch and the original Payment associations.
                }
            }
            return;
        }
        if (!$this->connections->save($candidate, $current)) {
            return;
        }
        try {
            $this->synchronize();
        } catch (ConnectionError $e) {
            $latest = $this->connections->getStored();
            if ($latest !== null && $latest->api_key === $candidate['api_key']
                && $latest->endpoint_id === $candidate['endpoint_id']) {
                $this->recordFailedCheck($latest, $e);
            }
        }
    }

    private function repairEndpoint(object $connection, string $url, string $context): void
    {
        $key = Host::db()->transactional(static function () use ($context) {
            $settings = Settings::get(true);
            if ($settings->bootstrap_context === $context && $settings->bootstrap_key) {
                return $settings->bootstrap_key;
            }
            $key = bin2hex(random_bytes(32));
            Settings::save(['bootstrap_context' => $context, 'bootstrap_key' => $key]);
            return $key;
        });
        try {
            $api = $this->api($connection->api_key, $connection->api_origin);
            if ($api->getStore()['store_id'] !== $connection->store_id) {
                throw new ConnectionError('store_identity_mismatch');
            }
            $result = $api->bootstrapEndpoint($url, $key);
        } catch (\Throwable $e) {
            throw ConnectionError::fromApi($e);
        }
        if ($result['resource_id'] !== $connection->endpoint_id) {
            // The bound endpoint disappeared during repair. Only merchant consent binds its replacement.
            Host::db()->update('tlypay_settings', ['bootstrap_context' => null, 'bootstrap_key' => null], ['id' => 1, 'bootstrap_key' => $key]);
            throw new ConnectionError('webhook_endpoint_mismatch');
        }
        Host::db()->transactional(function () use ($key, $result, $connection, $url) {
            if (Settings::get(true)->bootstrap_key !== $key) {
                return;
            }
            if (!isset($result['secret'])) {
                // The replay window elapsed. Keep the repair pending with a fresh key.
                Settings::save(['bootstrap_key' => bin2hex(random_bytes(32))]);
                return;
            }
            if ($this->connections->save(['endpoint_id' => $result['resource_id'], 'secret_current' => $result['secret'],
                'secret_pending' => null, 'webhook_url' => $url, 'ready' => false, 'next_check_at' => null], $connection)) {
                Settings::save(['bootstrap_context' => null, 'bootstrap_key' => null]);
            }
        });
    }

    public function syncIcons(string $site, ?string $currency, ?int $gatewayId = null): bool
    {
        $this->refresh($site, $currency);
        $ready = $this->connections->getReady();
        if (!$ready || $ready->last_err) {
            return false;
        }
        $marks = CheckoutIcons::accepted($this->connections->paymentAssets());
        Settings::saveAppearance($gatewayId, $marks);
        return true;
    }

    /** Whether the saved connection is due for its periodic check. */
    public function checkDue(int $now): bool
    {
        $connection = $this->connections->getStored();
        if ($connection === null || $connection->api_key === '') {
            return false;
        }
        return $connection->next_check_at === null || strtotime($connection->next_check_at . ' UTC') <= $now;
    }

    /**
     * Saves authoritative Secrets before acknowledging them, so TLY Pay confirms a rotation only
     * once this site can verify deliveries signed with the new Secret.
     *
     * @throws ConnectionError
     */
    public function synchronize(): void
    {
        $current = $this->connections->getStored();
        if ($current === null || $current->api_key === '') {
            throw new ConnectionError('api_key_required');
        }
        $proof = Contract::webhookSecret($current->secret_pending) ? $current->secret_pending : (string) $current->secret_current;
        try {
            $api = $this->api((string) $current->api_key, $current->api_origin);
            $result = $api->synchronizeConnection((string) $current->endpoint_id, (string) $current->webhook_url, $proof, false);
            $candidate = [
                'secret_current' => $result['webhook_secret'],
                'secret_pending' => $result['pending_webhook_secret'] === '' ? null : $result['pending_webhook_secret'],
            ];
            if ($candidate['secret_pending'] !== null && hash_equals($candidate['secret_current'], $candidate['secret_pending'])) {
                throw new ConnectionError('duplicate_webhook_secret');
            }
            if (!$this->connections->save($candidate, $current)) {
                throw new ConnectionError('persistence_failed');
            }
            $proof = $candidate['secret_pending'] ?? $candidate['secret_current'];
            $api->synchronizeConnection((string) $current->endpoint_id, (string) $current->webhook_url, $proof, true);
        } catch (ConnectionError $e) {
            throw $e;
        } catch (InvalidArgumentException $e) {
            throw new ConnectionError('invalid_webhook_binding');
        } catch (\Throwable $e) {
            throw ConnectionError::fromApi($e, $e->getMessage() === 'Invalid connection synchronization response' ? 'invalid_webhook_response' : null);
        }
    }

    /** Forgets the local connection after an explicit administrator decision. */
    public function disconnect(): void
    {
        Host::db()->transactional(function () {
            Host::db()->executeStatement('UPDATE tlypay_settings SET generation = generation + 1 WHERE id = 1');
            Settings::save(['bootstrap_key' => null, 'bootstrap_context' => null]);
            $this->connections->disconnect();
        });
    }

    /**
     * Reads the Store and verifies the Webhook binding; returns the ready candidate.
     *
     * @param array<string, mixed> $candidate
     * @return array<string, mixed>
     * @throws ConnectionError
     */
    private function validate(array $candidate, string $systemUrl, string $currency): array
    {
        if ($candidate['api_key'] === '') {
            throw new ConnectionError('api_key_required');
        }
        try {
            $webhookUrl = StoreConnection::callbackUrlForSystemUrl($systemUrl);
        } catch (InvalidArgumentException) {
            throw new ConnectionError('https_required');
        }
        try {
            $store = $this->api((string) $candidate['api_key'], $candidate['api_origin'])->getStore();
        } catch (\Throwable $e) {
            throw ConnectionError::fromApi($e);
        }
        if ($store['status'] !== 'active') {
            throw new ConnectionError('store_inactive');
        }
        if ($candidate['store_id'] !== '' && $candidate['store_id'] !== $store['store_id']) {
            throw new ConnectionError('store_identity_mismatch');
        }
        if ($store['primary_source']['kind'] !== 'fiat') {
            throw new ConnectionError('fiat_required');
        }
        if (strtoupper($store['primary_source']['ref']) !== strtoupper($currency)) {
            throw new ConnectionError('currency_mismatch');
        }
        if ($store['primary_source']['decimals'] > 18) {
            throw new ConnectionError('currency_precision_unsupported');
        }
        if ($candidate['endpoint_id'] === null || $candidate['secret_current'] === null) {
            throw new ConnectionError('webhook_endpoint_id_required');
        }
        try {
            $this->verifyBinding($candidate, 'secret_current', 'active');
        } catch (ConnectionError $e) {
            if ($e->publicCode !== 'webhook_secret_invalid' || $candidate['secret_pending'] === null) {
                throw $e;
            }
            // Rotation was confirmed after this site saved the pending Secret.
            $this->verifyBinding($candidate, 'secret_pending', 'active');
            $candidate['secret_current'] = $candidate['secret_pending'];
            $candidate['secret_pending'] = null;
        }
        if ($candidate['secret_pending'] !== null) {
            $this->verifyBinding($candidate, 'secret_pending', 'pending');
        }
        $now = time();
        return [
            'store_id' => $store['store_id'],
            'webhook_url' => $webhookUrl,
            'display_name' => $store['display_name'],
            'store_status' => $store['status'],
            'currency' => strtoupper($store['primary_source']['ref']),
            'source_decimals' => $store['primary_source']['decimals'],
            'merchant_domain' => is_string($store['merchant_site_registrable_domain']) ? $store['merchant_site_registrable_domain'] : '',
            'payments_ready' => $store['payments_ready'],
            'payment_assets' => $store['payment_assets'],
            'ready' => true,
            'last_err' => '',
            'validated_at' => gmdate('Y-m-d H:i:s', $now),
            'next_check_at' => gmdate('Y-m-d H:i:s', $now + self::CHECK_INTERVAL_SECS),
        ] + $candidate;
    }

    /**
     * @param array<string, mixed> $candidate
     * @throws ConnectionError On scope, ownership, Secret, status or response mismatch.
     */
    private function verifyBinding(array $candidate, string $field, string $expectedKind): void
    {
        try {
            $binding = $this->api((string) $candidate['api_key'], $candidate['api_origin'])
                ->verifyWebhookBinding((string) $candidate['endpoint_id'], (string) $candidate[$field]);
        } catch (PublicApiException $e) {
            $code = match (true) {
                $e->getCode() === 401 && $e->err === 'webhook_secret_invalid' => 'webhook_secret_invalid',
                $e->getCode() === 404 => 'webhook_endpoint_mismatch',
                default => null,
            };
            throw ConnectionError::fromApi($e, $code);
        } catch (\Throwable $e) {
            throw ConnectionError::fromApi($e, $e instanceof InvalidArgumentException ? 'invalid_webhook_binding' : null);
        }
        if ($binding['secret_kind'] !== $expectedKind) {
            throw new ConnectionError('invalid_webhook_binding');
        }
        if ($binding['status'] !== 'active') {
            throw new ConnectionError('webhook_endpoint_inactive');
        }
    }

    /**
     * A definitive rejection withdraws the gateway; a transient failure keeps it and schedules the
     * next check early.
     */
    private function recordFailedCheck(object $connection, ConnectionError $e, bool $repairRequired = false): void
    {
        $fields = ['last_err' => $e->publicCode];
        if ($repairRequired) {
            $fields['ready'] = false;
        }
        if ($e->retryable) {
            $delay = $e->retryAfterSecs === null
                ? (ReleaseConfig::paymentRecoveryDelaySecs() ?? self::MIN_EARLY_CHECK_SECS)
                : min(max($e->retryAfterSecs, self::MIN_EARLY_CHECK_SECS), self::MAX_EARLY_CHECK_SECS);
            $fields['next_check_at'] = gmdate('Y-m-d H:i:s', time() + $delay);
        } else {
            $fields['ready'] = false;
            $fields['next_check_at'] = gmdate('Y-m-d H:i:s', time() + self::CHECK_INTERVAL_SECS);
        }
        $this->connections->save($fields, $connection);
    }

    /**
     * Validates credential shapes without logging their values.
     *
     * @param array<string, mixed> $candidate
     * @throws ConnectionError
     */
    private static function validateShapes(array $candidate): void
    {
        $key = (string) $candidate['api_key'];
        if ($key !== '' && (strlen($key) !== 41 || !str_starts_with($key, 'tly_live_'))) {
            throw new ConnectionError('invalid_api_key');
        }
        if ($candidate['endpoint_id'] !== null && !Contract::webhookEndpointId($candidate['endpoint_id'])) {
            throw new ConnectionError('invalid_webhook_endpoint_id');
        }
        foreach (['secret_current', 'secret_pending'] as $field) {
            if ($candidate[$field] !== null && !Contract::webhookSecret($candidate[$field])) {
                throw new ConnectionError('invalid_webhook_secret');
            }
        }
        if ($candidate['secret_pending'] !== null
            && hash_equals((string) $candidate['secret_current'], (string) $candidate['secret_pending'])) {
            throw new ConnectionError('duplicate_webhook_secret');
        }
    }

    /**
     * The stored credentials and binding as a candidate; a missing row is an empty connection.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(?object $stored): array
    {
        return [
            'api_origin' => $stored->api_origin ?? null,
            'widget_origin' => $stored->widget_origin ?? null,
            'store_id' => (string) ($stored->store_id ?? ''),
            'api_key' => (string) ($stored->api_key ?? ''),
            'endpoint_id' => Contract::webhookEndpointId($stored->endpoint_id ?? null) ? $stored->endpoint_id : null,
            'secret_current' => is_string($stored->secret_current ?? null) && $stored->secret_current !== '' ? $stored->secret_current : null,
            'secret_pending' => is_string($stored->secret_pending ?? null) && $stored->secret_pending !== '' ? $stored->secret_pending : null,
        ];
    }

    private function api(string $apiKey, ?string $origin): PublicApi
    {
        $origin = ReleaseConfig::origin($origin) ?? throw new ConnectionError('connection_unavailable');
        return new PublicApi(($this->transportFactory)($origin), $apiKey);
    }
}
