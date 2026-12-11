<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use InvalidArgumentException;
use RuntimeException;

final class Webhook
{
    public function __construct(private ConnectionRepository $connections = new ConnectionRepository,
        private EventRepository $events = new EventRepository, private ?Payments $payments = null) {}

    /** The controller sends the exact response bytes, including for endpoint.ping. */
    public function receive(string $body, array $headers, int $now): array
    {
        try {
            [$connection, $secrets] = $this->connections->getReceivable() ?? throw new RuntimeException('Disconnected');
            $secret = SignedEvent::authenticate($body, $headers, $secrets, $now, 300);
            $type = SignedEvent::type($body);
            $eventId = $headers['x-tly-webhook-id'];
            if ($type === ConnectionCheck::EVENT_TYPE) {
                if (ConnectionCheck::endpoint($body, $eventId) !== $connection->endpoint_id) {
                    throw new InvalidArgumentException('Endpoint mismatch');
                }
                $answer = ConnectionCheck::answer($eventId);
                return [200, $answer, ['Content-Type' => 'application/json', ConnectionCheck::ACK_HEADER =>
                    ConnectionCheck::ack($secret, $headers['x-tly-webhook-timestamp'], $eventId, $answer)]];
            }
            if ($type !== null && $type !== SignedEvent::PAYMENT_UPDATED) {
                return [204, '', []];
            }
            $event = SignedEvent::envelope($body, $headers);
            $data = $event['data'];
            $ref = $data['client_ref'] ?? null;
            if ($ref !== null && $ref !== $connection->client_ref) {
                return [204, '', []];
            }
            $deadline = microtime(true) + 5;
            $payments = $this->payments ?? new Payments($this->connections,
                static function ($method, $path, $headers, $bytes) use ($deadline, $connection) {
                    $seconds = (int) floor($deadline - microtime(true));
                    if ($seconds < 1) {
                        throw new RuntimeException('Webhook deadline reached');
                    }
                    return (new CurlTransport($connection->api_origin, $seconds))($method, $path, $headers, $bytes);
                });
            $intent = Host::row('SELECT * FROM tlypay_payments WHERE payment_id = ?', [$data['payment_id']]);
            if (!$intent && $ref !== null && is_string($data['order_ref'] ?? null)) {
                // The scheduler continues recovery if this bounded delivery cannot finish.
                $candidates = Host::rows('SELECT * FROM tlypay_payments WHERE store_id = ? AND api_origin = ? AND order_ref = ?
                    AND payment_id IS NULL AND creation_err IS NULL ORDER BY id DESC LIMIT 2',
                    [$connection->store_id, $connection->api_origin, $data['order_ref']]);
                foreach ($candidates as $candidate) {
                    try {
                        $recovered = $payments->reconcile($candidate, associationOnly: true);
                    } catch (\Throwable $error) {
                        if (Payments::find((int) $candidate->id)->creation_err !== null) {
                            continue;
                        }
                        throw new RuntimeException('Unable to recover Payment association', 0, $error);
                    }
                    if ($recovered->payment_id === $data['payment_id']) {
                        $intent = $recovered;
                        break;
                    }
                }
                if (!$intent && count($candidates) === 2) {
                    throw new RuntimeException('Association recovery pending');
                }
            }
            if (!$intent || $intent->store_id !== $connection->store_id || $intent->api_origin !== $connection->api_origin) {
                if ($ref !== null) {
                    Host::$di['logger']->notice('TLY Pay ignored an unassociated event', ['event' => $eventId]);
                }
                return [204, '', []];
            }
            SignedEvent::validatePayment($event);
            $mismatch = !Payments::matches($intent, $data);
            $saved = $this->events->record($event, hash('sha256', $body), $mismatch);
            if (!$saved || $mismatch) {
                Host::$di['logger']->warning('TLY Pay notification conflict', ['event' => $eventId, 'payment' => $data['payment_id']]);
            } else {
                try {
                    (new Maintenance($payments, $this->events))->applyEvent($saved);
                } catch (\Throwable) {
                    Host::$di['logger']->warning('TLY Pay recorded notification deferred', ['event' => $eventId]);
                }
            }
            return [204, '', []];
        } catch (WebhookUnauthenticated) {
            return [401, '', []];
        } catch (InvalidArgumentException) {
            Host::$di['logger']->notice('TLY Pay received an invalid notification');
            return [400, '', []];
        } catch (\Throwable) {
            return [503, '', []];
        }
    }
}
