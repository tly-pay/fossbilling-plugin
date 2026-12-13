<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Api;

use Box\Mod\Tlypay\Core\{Checkout, ConnectionRepository, Host, InvoiceAccount, PaymentIntent, ReleaseConfig, Settings};

final class Guest extends \FOSSBilling\Api\AbstractApi
{
    /** Public presentation only. The invoice service owns checkout authorization. */
    public function option(): ?array
    {
        foreach ($this->options() as $option) {
            if ($option['html'] !== null) {
                return $option;
            }
        }
        return null;
    }

    /** The host already renders native radio buttons. Null HTML suppresses that gateway. */
    public function options(array $data = []): array
    {
        Host::$di = $this->getDi();
        $bound = (new ConnectionRepository)->getBound();
        $available = $bound && $bound->payments_ready && ReleaseConfig::complete();
        $ready = $available && $bound->ready && $bound->currency === Host::currency();
        $existingGateway = null;
        $embedded = $available && Settings::get()->mode === 'embedded';
        if ($available && isset($data['hash'])) {
            if (!is_string($data['hash']) || !preg_match('/\A[a-z0-9]+\z/D', $data['hash'])) {
                return [];
            }
            $invoice = Host::$di['db']->findOne('Invoice', 'hash = ?', [$data['hash']]);
            if (!$invoice instanceof \Model_Invoice || $invoice->status !== \Model_Invoice::STATUS_UNPAID) {
                return [];
            }
            Host::service('invoice')->checkInvoiceAuth($invoice, \Box\Mod\Invoice\InvoiceOperation::PAYMENT);
            $ready = $ready && $invoice->currency === $bound->currency;
            $attempt = Host::row("SELECT * FROM tlypay_payments WHERE invoice_id = ? AND store_id = ? AND api_origin = ?
                AND creation_err IS NULL AND note IS NULL AND credited = 0
                AND (status IS NULL OR status IN ('open','partially_paid')) ORDER BY attempt_no DESC LIMIT 1",
                [$invoice->id, $bound->store_id, $bound->api_origin]);
            if ($attempt && InvoiceAccount::read((int) $invoice->id)?->matches($attempt)) {
                $existingGateway = (int) $attempt->gateway_id;
                $embedded = PaymentIntent::embedded($attempt->request_json);
            }
        }
        $preload = $embedded ? '<script data-tly-widget async referrerpolicy="no-referrer" src="'
            . Checkout::escape(ReleaseConfig::widgetScriptUrl()) . '"></script>' : '';
        $options = [];
        foreach (Settings::gateways() as $gateway) {
            if ($gateway->enabled) {
                $options[] = ['id' => (int) $gateway->id, 'html' => $gateway->allow_single && ($ready || (int) $gateway->id === $existingGateway)
                    ? $preload . Checkout::option(Settings::appearance($gateway)) : null];
            }
        }
        return $options;
    }
}
