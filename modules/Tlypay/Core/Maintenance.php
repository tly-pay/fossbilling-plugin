<?php

namespace Box\Mod\Tlypay\Core;

final class Maintenance
{
    public function __construct(private Payments $payments = new Payments, private EventRepository $events = new EventRepository) {}

    public function run(): void
    {
        $connection = new ConnectionService(new ConnectionRepository);
        if ($connection->checkDue(time())) {
            try {
                $connection->refresh(SYSTEM_URL, Host::currency());
            } catch (\Throwable) {
                Host::$di['logger']->warning('TLY Pay store check deferred');
            }
        }
        foreach (Host::rows("SELECT * FROM tlypay_payments WHERE receipt_state = 'pending' ORDER BY id LIMIT 25") as $row) {
            try {
                InvoiceAccount::notify($row);
            } catch (\Throwable) {
                Host::$di['logger']->warning('Check payment receipt delivery for invoice ' . $row->invoice_id);
            }
        }
        foreach ($this->events->due(25) as $event) {
            $this->applyEvent($event);
        }
        foreach (Payments::due() as $intent) {
            $this->repair($intent);
        }
    }

    public function applyEvent(object $event): void
    {
        $token = $this->events->claim($event->id);
        if (!$token) {
            return;
        }
        try {
            $intent = Host::row('SELECT * FROM tlypay_payments WHERE payment_id = ?', [$event->payment_id]) ?? throw new \RuntimeException('Missing payment record');
            $result = $this->payments->reconcile($intent, $event);
            // A delayed notification can synchronize a newer payment snapshot.
            $current = $result->status === $event->signed_status
                && (int) $result->status_version === (int) $event->signed_status_version;
            // A missed funded status can be the first evidence of funds on a closed payment.
            $lateFunds = !$intent->note && in_array($result->status, ['expired', 'cancelled'], true)
                && in_array($event->signed_status, ['partially_paid', 'paid', 'overpaid'], true);
            $review = $result->note && $event->signed_status !== 'open' && ($current || $lateFunds);
            $this->events->complete($event->id, $token, $review ? 'manual_review' : 'synchronized');
        } catch (\InvalidArgumentException) {
            Host::$di['logger']->warning('TLY Pay notification requires review', ['event' => $event->event_id]);
            $this->events->complete($event->id, $token, 'manual_review');
        } catch (\Throwable $error) {
            Host::$di['logger']->warning('TLY Pay notification synchronization deferred', ['event' => $event->event_id]);
            $delay = $error instanceof PublicApiException ? $error->retryAfterSecs : null;
            $this->events->retry($event->id, $token, 'sync_pending', max(60, min(3600, $delay ?? 60)));
        }
    }

    public function cancelInvoice(int $id): void
    {
        foreach (Host::rows("SELECT * FROM tlypay_payments WHERE invoice_id = ? AND creation_err IS NULL
            AND (status IS NULL OR status IN ('open', 'partially_paid'))", [$id]) as $intent) {
            $this->repair($intent);
        }
    }

    private function repair(object $intent): void
    {
        try {
            $this->payments->reconcile($intent);
        } catch (\Throwable $error) {
            if (!$error instanceof PublicApiException) {
                Payments::defer($intent);
            }
            Host::$di['logger']->notice('TLY Pay invoice synchronization deferred', ['intent' => $intent->id]);
        }
    }
}
