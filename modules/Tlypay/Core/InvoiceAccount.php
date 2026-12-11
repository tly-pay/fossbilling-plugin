<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use Model_Invoice;
use Model_InvoiceItem;

final class InvoiceAccount
{
    private function __construct(
        public Model_Invoice $invoice,
        public string $reference,
        public string $total,
        public string $digest
    ) {}

    public static function read(int $id, bool $lock = false): ?self
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $header = Host::db()->fetchAssociative(
            'SELECT id, client_id, serie, nr, currency, taxrate, hash, gateway_id, approved, status FROM invoice WHERE id = ?' . $suffix, [$id]
        );
        if (!$header || $header['status'] !== Model_Invoice::STATUS_UNPAID) {
            return null;
        }
        // Status is a lock-time gate. Keep the original persisted digest format.
        unset($header['status']);
        $items = Host::db()->fetchAllAssociative(
            'SELECT id, type, rel_id, task, period, status, title, unit, quantity, price, taxed, charged
             FROM invoice_item WHERE invoice_id = ? ORDER BY id' . $suffix, [$id]
        );
        $invoice = Host::$di['db']->load('Invoice', $id);
        if (!$invoice instanceof Model_Invoice || $invoice->status !== Model_Invoice::STATUS_UNPAID) {
            return null;
        }
        $service = Host::service('invoice');
        $total = $service->getTotalWithTax($invoice);
        if (!is_finite($total) || $total <= 0 || $total * PHP_FLOAT_EPSILON >= 0.01) {
            return null;
        }
        $summary = $service->toApiSummaryArray($invoice->unbox()->export());
        return new self($invoice, (string) $summary['serie_nr'], number_format($total, 2, '.', ''),
            hash('sha256', json_encode([$header, $items], JSON_THROW_ON_ERROR)));
    }

    public function matches(object $row): bool
    {
        return $row->invoice_digest === $this->digest && $row->order_ref === $this->reference
            && $this->invoice->currency === $row->currency && (int) $this->invoice->client_id === (int) $row->client_id
            && InvoiceMoney::tryToRaw($this->total, (int) $row->source_decimals) === $row->amount_raw;
    }

    public function hasNativePosting(): bool
    {
        $id = $this->invoice->id;
        return (bool) Host::db()->fetchOne(
            "SELECT id FROM `transaction` WHERE invoice_id = ? AND status = 'processed' LIMIT 1 FOR UPDATE", [$id]
        ) || (bool) Host::db()->fetchOne(
            // The invoice lock precedes this snapshot. The host has no rel_id index on
            // this ledger, so a locking scan here would lock unrelated clients' funds.
            "SELECT id FROM client_balance WHERE type = 'invoice' AND rel_id = ? AND amount > 0 LIMIT 1", [(string) $id]
        );
    }

    /** Run only inside the shared billing transaction with the unpaid invoice and items locked. */
    public function settle(object $row): void
    {
        $invoice = $this->invoice;
        $tx = Host::$di['db']->dispense('Transaction');
        $tx->invoice_id = $invoice->id;
        $tx->gateway_id = $row->gateway_id;
        $tx->txn_id = $row->payment_id;
        $tx->type = \Payment_Transaction::TXTYPE_PAYMENT;
        $tx->txn_status = \Payment_Transaction::STATUS_COMPLETE;
        $tx->status = \Model_Transaction::STATUS_PROCESSED;
        $tx->amount = $this->total;
        $tx->currency = $row->currency;
        $tx->note = 'TLY Pay transaction ' . $row->payment_id;
        $tx->created_at = $tx->updated_at = date('Y-m-d H:i:s');
        Host::$di['db']->store($tx);

        $invoice->gateway_id = $row->gateway_id;
        Host::service('invoice')->markAsPaid($invoice, false, false, true);
        $deposit = 0.0;
        $items = Host::$di['db']->find('InvoiceItem', 'invoice_id = ?', [$invoice->id]);
        $deposits = array_filter($items, static fn ($item) => $item->type === Model_InvoiceItem::TYPE_DEPOSIT);
        if ($deposits && count($items) === count($deposits)) {
            // The host rounds tax once for the entire invoice.
            $deposit = (float) $this->total;
        } else {
            foreach ($deposits as $item) {
                $deposit += Host::service('invoice', 'InvoiceItem')->getTotalWithTax($item);
            }
        }
        if ($deposit > 0) {
            $client = Host::$di['db']->getExistingModelById('Client', $invoice->client_id, 'Client not found');
            if ($client->currency !== $row->currency) {
                throw new \RuntimeException('The deposit currency has changed.');
            }
            Host::service('client')->addFunds($client, min($deposit, (float) $this->total), $tx->note,
                ['type' => 'invoice', 'rel_id' => (string) $invoice->id]);
        }
    }

    /** Recovery can deliver a pending receipt. The native activation batch owns pending item tasks. */
    public static function notify(object $row): void
    {
        self::sendReceipt($row, false);
    }

    public static function finishSettlement(object $row): void
    {
        self::sendReceipt($row, true);
    }

    private static function sendReceipt(object $row, bool $justSettled): void
    {
        if (Host::db()->update(Payments::TABLE, ['receipt_state' => 'sending'],
            ['id' => $row->id, 'receipt_state' => 'pending']) !== 1) {
            return;
        }
        Host::$di['events_manager']->fire(['event' => 'onAfterAdminInvoicePaymentReceived',
            'params' => ['id' => $row->invoice_id]]);
        if ($justSettled) {
            $items = Host::$di['db']->find('InvoiceItem', 'invoice_id = ?', [$row->invoice_id]);
            $service = Host::service('invoice', 'InvoiceItem');
            foreach ($items as $item) {
                try {
                    $service->executeTask($item);
                } catch (\Exception $e) {
                    Host::$di['logger']->warning($e->getMessage());
                }
            }
        }
        Host::db()->update(Payments::TABLE, ['receipt_state' => 'sent'], ['id' => $row->id]);
    }
}
