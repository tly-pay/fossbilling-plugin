<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay;

use Box\Mod\Tlypay\Core\{Checkout, ClientRef, Host, Maintenance, Payments, Settings, Version};
use Pimple\Container;

final class Service implements \FOSSBilling\InjectionAwareInterface, \FOSSBilling\Interfaces\WidgetProviderInterface
{
    public function __construct(private Payments $payments = new Payments) {}

    public function setDi(Container $di): void
    {
        Host::$di = $di;
    }

    public function getDi(): Container
    {
        return Host::$di;
    }

    public function getWidgets(): array
    {
        return [['slot' => 'client.theme.body.end', 'template' => 'mod_tlypay_invoice_option']];
    }

    public function getModulePermissions(): array
    {
        return ['manage' => ['type' => 'bool', 'display_name' => 'Manage TLY Pay',
            'description' => 'View invoice payments, reconcile payments and manage the store connection.']];
    }

    public function install(): void
    {
        foreach (explode(';', file_get_contents(__DIR__ . '/schema.sql')) as $sql) {
            if (trim($sql) !== '') {
                Host::db()->executeStatement(trim($sql));
            }
        }
        Host::db()->executeStatement('INSERT INTO tlypay_settings (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 1');
        Host::db()->transactional(static function () {
            Settings::get(true);
            if (!Host::db()->fetchOne('SELECT id FROM tlypay_connection WHERE id = 1')) {
                Host::db()->insert('tlypay_connection', ['id' => 1, 'client_ref' => ClientRef::generate(),
                    'api_key' => '', 'webhook_url' => '']);
            }
        });
    }

    public function update(array $manifest): void
    {
        $this->install();
        Host::db()->executeStatement("UPDATE extension SET version = ? WHERE type = 'mod' AND name = 'tlypay' AND status = 'installed'",
            [(string) ($manifest['version'] ?? Version::NUMBER)]);
    }

    /** FOSSBilling 0.8.9 never calls update() and keeps the activation-time version, so run it once after the files change. */
    public function syncVersion(): void
    {
        $stored = Host::db()->fetchOne("SELECT version FROM extension WHERE type = 'mod' AND name = 'tlypay' AND status = 'installed'");
        if ($stored !== false && $stored !== Version::NUMBER) {
            $this->update(['version' => Version::NUMBER]);
        }
    }

    public function checkout(int $invoiceId, int $gatewayId): string
    {
        return Checkout::render($this->payments->checkout($invoiceId, $gatewayId));
    }

    public static function onBeforeAdminCronRun(\Box_Event $event): void
    {
        Host::$di = $event->getDi();
        Host::service('tlypay')->syncVersion();
        (new Maintenance(Host::service('tlypay')->payments))->run();
    }

    public static function onAfterAdminInvoiceUpdate(\Box_Event $event): void
    {
        Host::$di = $event->getDi();
        (new Maintenance(Host::service('tlypay')->payments))->cancelInvoice((int) $event->getParameters()['id']);
    }

    public static function onAfterAdminInvoiceDelete(\Box_Event $event): void
    {
        self::onAfterAdminInvoiceUpdate($event);
    }
}
