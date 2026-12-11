<?php

declare(strict_types=1);

final class Payment_Adapter_Tlypaygateway
{
    private Pimple\Container $di;

    public function __construct(private array $config) {}

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public static function getConfig(): array
    {
        $version = json_decode(file_get_contents(__DIR__ . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR)['version'];
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'can_load_in_iframe' => false,
            'description' => 'Activate the TLY Pay module and connect your store under Invoices > TLY Pay. Enable one-time payments for your store currency.',
            'logo' => ['logo' => "Tlypaygateway/tly-pay-mark-{$version}.svg", 'height' => '48px', 'width' => '48px'],
            'form' => [],
        ];
    }

    public function getHtml(FOSSBilling\Api\Proxy $api_admin, int $invoice_id, bool $subscription): string
    {
        $invoiceUrl = $this->config['invoice_url'] ?? $this->di['url']->link('invoice');
        $link = '<a href="' . htmlspecialchars($invoiceUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">Back to invoice</a>';
        $paid = fn () => $this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoice_id]) === Model_Invoice::STATUS_PAID;
        try {
            if (!$paid()) {
                if ($subscription) {
                    return '<p>Choose a one-time invoice payment.</p>' . $link;
                }
                if (!$this->di['mod_service']('extension')->isExtensionActive('mod', 'tlypay')) {
                    return '<p>Crypto payment is unavailable.</p>' . $link;
                }
                try {
                    return $this->di['mod_service']('tlypay')->checkout($invoice_id, (int) $this->config['gateway_id']);
                } catch (Throwable $error) {
                    // Checkout can settle the previous attempt before it tries to reserve a window.
                    if (!$paid()) {
                        throw $error;
                    }
                }
            }
            $destination = json_encode($invoiceUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
            return $link . '<script>window.location.replace(' . $destination . ');</script>';
        } catch (Throwable) {
            $this->di['logger']->notice('TLY Pay checkout unavailable for invoice ' . $invoice_id);
            return '<p>Crypto payment is unavailable. Check your invoice for payment options.</p>' . $link;
        }
    }

    public function processTransaction(FOSSBilling\Api\Proxy $api_admin, int $id, array $data, int $gateway_id): void
    {
        throw new FOSSBilling\InformationException('Use the signed TLY Pay webhook registered by the module.');
    }
}
