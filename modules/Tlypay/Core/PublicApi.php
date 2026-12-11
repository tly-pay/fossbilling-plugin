<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Store-scoped Public API operations with a host-owned HTTP transport. */
final class PublicApi
{
    public const PLATFORM = 'fossbilling';

    /** @var callable(string, string, array<string, string>, ?string): array{status: int, body: string} */
    private $send;

    /**
     * @param callable(string, string, array<string, string>, ?string): array{status: int, body: string} $send
     * @param string|null $apiKey Store API Key, or null for the unauthenticated connection exchange only.
     */
    public function __construct(callable $send, private ?string $apiKey)
    {
        if ($apiKey !== null && ($apiKey === '' || preg_match('/\A[\x21-\x7e]+\z/D', $apiKey) !== 1)) {
            throw new InvalidArgumentException('Missing API Key');
        }
        $this->send = $send;
    }

    /**
     * Exchanges a one-time authorization code with the locally held PKCE verifier for the Store
     * credentials; the existing API Key is reused by TLY Pay when it is still authorized.
     *
     * @return array{api_key: string, webhook_endpoint_id: string, webhook_secret: string, pending_webhook_secret: string}
     */
    public function exchangeConnection(string $code, string $verifier, string $redirectUri, string $existingApiKey): array
    {
        if ($code === '' || $verifier === '' || $redirectUri === '') {
            throw new InvalidArgumentException('Incomplete connection exchange');
        }
        $response = $this->request('POST', '/v1/plugins/' . self::PLATFORM . '/exchange', json_encode([
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
            'existing_api_key' => $existingApiKey,
        ], JSON_THROW_ON_ERROR));
        foreach (['api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret'] as $field) {
            if (!is_string($response[$field] ?? null) || ($field !== 'pending_webhook_secret' && $response[$field] === '')) {
                throw new RuntimeException('Invalid connection exchange response');
            }
        }
        return array_intersect_key($response, array_flip([
            'api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret',
        ]));
    }

    /**
     * Synchronizes the signing Secrets of this site's endpoint, or acknowledges their durable
     * local installation so TLY Pay may confirm a rotation.
     *
     * @return array{webhook_secret: string, pending_webhook_secret: string}
     */
    public function synchronizeConnection(string $endpointId, string $webhookUrl, string $secret, bool $acknowledge): array
    {
        if (!Contract::webhookEndpointId($endpointId) || !Contract::webhookSecret($secret) || $webhookUrl === '') {
            throw new InvalidArgumentException('Invalid connection synchronization');
        }
        $response = $this->request('POST', '/v1/plugins/' . self::PLATFORM . '/connection', json_encode([
            'webhook_endpoint_id' => $endpointId,
            'webhook_url' => $webhookUrl,
            'secret' => $secret,
            'acknowledge' => $acknowledge,
        ], JSON_THROW_ON_ERROR));
        if (!Contract::webhookSecret($response['webhook_secret'] ?? null)
            || !is_string($response['pending_webhook_secret'] ?? null)
            || ($response['pending_webhook_secret'] !== '' && !Contract::webhookSecret($response['pending_webhook_secret']))) {
            throw new RuntimeException('Invalid connection synchronization response');
        }
        return ['webhook_secret' => $response['webhook_secret'], 'pending_webhook_secret' => $response['pending_webhook_secret']];
    }

    /** @return array{payment_id: string} */
    public function createPayment(string $idempotencyKey, string $requestJson): array
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 255
            || preg_match('/\A[\x21-\x7e]+\z/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Invalid Payment idempotency key');
        }
        PaymentIntent::validateJson($requestJson);
        $response = $this->request('POST', '/v1/payments', $requestJson, $idempotencyKey);
        if (!Contract::hasFields($response, ['payment_id']) || !Contract::paymentId($response['payment_id'])) {
            throw new RuntimeException('Invalid Payment creation response');
        }
        return $response;
    }

    /** @return array<string, mixed> */
    public function getStore(): array
    {
        return Contract::storeView($this->request('GET', '/v1/store'));
    }

    /** @return array<string, mixed> */
    public function getPayment(string $paymentId): array
    {
        if (!Contract::paymentId($paymentId)) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        return Contract::paymentView($this->request('GET', '/v1/payments/' . $paymentId), $paymentId);
    }

    /** @return array<string, mixed> */
    public function cancelPayment(string $paymentId): array
    {
        if (!Contract::paymentId($paymentId)) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
        $payment = Contract::paymentView(
            $this->request('POST', '/v1/payments/' . $paymentId . '/cancel'), $paymentId
        );
        if (!in_array($payment['status'], ['cancelled', 'expired'], true)) {
            throw new RuntimeException('Payment cancellation was not confirmed');
        }
        return $payment;
    }

    public function bootstrapEndpoint(string $url, string $key): array
    {
        $result = $this->request('POST', '/v1/webhook-endpoints', json_encode(['url' => $url], JSON_THROW_ON_ERROR), $key);
        if (!Contract::webhookEndpointId($result['resource_id'] ?? null)
            || (array_key_exists('secret', $result) && !Contract::webhookSecret($result['secret']))) {
            throw new RuntimeException('Invalid Webhook bootstrap response');
        }
        return $result;
    }

    /** @return array{resource_id: string, status: string, secret_kind: string} */
    public function verifyWebhookBinding(string $endpointId, string $secret): array
    {
        if (!Contract::webhookEndpointId($endpointId) || !Contract::webhookSecret($secret)) {
            throw new InvalidArgumentException('Invalid Webhook binding');
        }
        $response = $this->request(
            'POST', '/v1/webhook-endpoints/' . $endpointId . '/verify',
            json_encode(['secret' => $secret], JSON_THROW_ON_ERROR)
        );
        if (!Contract::hasFields($response, ['resource_id', 'status', 'secret_kind'])
            || $response['resource_id'] !== $endpointId
            || !in_array($response['status'], ['active', 'disabled'], true)
            || !in_array($response['secret_kind'], ['active', 'pending'], true)) {
            throw new RuntimeException('Invalid Webhook binding response');
        }
        return $response;
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?string $body = null, ?string $idempotencyKey = null): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->apiKey !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $response = ($this->send)($method, $path, $headers, $body);
        if (!is_array($response) || !is_int($response['status'] ?? null)
            || !is_string($response['body'] ?? null) || strlen($response['body']) > 65536
            || $response['status'] < 200 || $response['status'] >= 300) {
            // The status and error identifier let the admin explain the failure.
            throw PublicApiException::fromResponse($response);
        }
        try {
            $decoded = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid Public API JSON response', 0, $e);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException('Invalid Public API response');
        }
        return $decoded;
    }
}
