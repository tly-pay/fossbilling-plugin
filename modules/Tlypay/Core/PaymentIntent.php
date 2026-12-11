<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use JsonException;

/**
 * Builds the exact creation request persisted before contacting TLY Pay. Every new request names the
 * invoice page the client returns to (`return_url`: after a paid Widget close, and from the Hosted page
 * through its button once paid); an embedded request also binds the Payment to this site's HTTPS
 * origin. A request is embedded exactly when it carries `checkout_origin`; a hosted request saved
 * before hosted requests named the invoice page carries neither and is replayed as saved.
 */
final class PaymentIntent
{
    public static function requestJson(
        string $invoiceId,
        string $currency,
        string $amountRaw,
        string $clientRef,
        ?string $checkoutOrigin = null,
        ?string $returnUrl = null
    ): string {
        if ($invoiceId === '' || strlen($invoiceId) > 128 || !ClientRef::valid($clientRef)
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || preg_match('/\A[1-9][0-9]*\z/D', $amountRaw) !== 1
            || ($checkoutOrigin !== null && $returnUrl === null)) {
            throw new InvalidArgumentException('Invalid Payment creation intent');
        }
        $request = [
            'order_ref' => $invoiceId,
            'source_amount' => [
                'kind' => 'fiat',
                'currency' => $currency,
                'amount_raw' => $amountRaw,
            ],
            'client_ref' => $clientRef,
        ];
        if ($returnUrl !== null) {
            $return = parse_url($returnUrl);
            if (!is_array($return) || ($return['scheme'] ?? null) !== 'https'
                || !is_string($return['host'] ?? null) || $return['host'] === ''
                || isset($return['user']) || isset($return['pass']) || isset($return['fragment'])) {
                throw new InvalidArgumentException('Invalid Payment creation intent');
            }
        }
        if ($checkoutOrigin !== null) {
            $origin = parse_url($checkoutOrigin);
            if (!is_array($origin) || ($origin['scheme'] ?? null) !== 'https'
                || !is_string($origin['host'] ?? null)
                || isset($origin['user']) || isset($origin['pass']) || isset($origin['path'])
                || isset($origin['query']) || isset($origin['fragment']) || isset($origin['port'])
                || !str_starts_with((string) $returnUrl, $checkoutOrigin . '/')) {
                throw new InvalidArgumentException('Invalid Payment creation intent');
            }
            $request['checkout_origin'] = $checkoutOrigin;
        }
        if ($returnUrl !== null) {
            $request['return_url'] = $returnUrl;
        }
        return json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function validateJson(string $requestJson): void
    {
        try {
            $request = json_decode($requestJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid persisted Payment request', 0, $e);
        }
        $fields = ['order_ref', 'source_amount', 'client_ref'];
        $embedded = is_array($request) && array_key_exists('checkout_origin', $request);
        $returns = is_array($request) && array_key_exists('return_url', $request);
        if ($embedded) {
            $fields[] = 'checkout_origin';
        }
        if ($returns) {
            $fields[] = 'return_url';
        }
        if (!is_array($request) || !Contract::exactFields($request, $fields)
            || !is_array($request['source_amount'])
            || !Contract::exactFields($request['source_amount'], ['kind', 'currency', 'amount_raw'])
            || $request['source_amount']['kind'] !== 'fiat'
            || !is_string($request['order_ref'])
            || !is_string($request['source_amount']['currency'])
            || !is_string($request['source_amount']['amount_raw'])
            || !is_string($request['client_ref'])
            || ($embedded && (!$returns || !is_string($request['checkout_origin'])))
            || ($returns && !is_string($request['return_url']))) {
            throw new InvalidArgumentException('Invalid persisted Payment request');
        }
        $canonical = self::requestJson(
            $request['order_ref'],
            $request['source_amount']['currency'],
            $request['source_amount']['amount_raw'],
            $request['client_ref'],
            $embedded ? $request['checkout_origin'] : null,
            $returns ? $request['return_url'] : null
        );
        if ($canonical !== $requestJson) {
            throw new InvalidArgumentException('Payment request bytes changed');
        }
    }

    /** Whether a persisted request was created for the embedded Widget. */
    public static function embedded(string $requestJson): bool
    {
        $request = json_decode($requestJson, true, 16);
        return is_array($request) && is_string($request['checkout_origin'] ?? null);
    }

}
