<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

final class Settings
{
    private const GATEWAYS = "SELECT id, name, enabled, allow_single, config FROM pay_gateway WHERE gateway = 'Tlypaygateway'";

    public static function get(bool $lock = false): object
    {
        return Host::row('SELECT * FROM tlypay_settings WHERE id = 1' . ($lock ? ' FOR UPDATE' : '')) ?? throw new \RuntimeException('Activate the TLY Pay module before opening its settings.');
    }

    public static function save(array $fields): void
    {
        Host::db()->update('tlypay_settings', $fields, ['id' => 1]);
    }

    public static function site(): string
    {
        return self::get()->site === 'test' ? 'test' : 'standard';
    }

    public static function gateways(): array
    {
        return Host::rows(self::GATEWAYS . ' ORDER BY enabled DESC, allow_single DESC, id');
    }

    public static function gateway(?int $id = null): ?object
    {
        if ($id === null) {
            return self::gateways()[0] ?? null;
        }
        return Host::row(self::GATEWAYS . ' AND id = ?', [$id])
            ?? throw new \FOSSBilling\InformationException('TLY Pay gateway not found.', [], 404);
    }

    public static function saveAppearance(?int $gatewayId, array $marks, ?bool $coinNames = null): void
    {
        Host::db()->transactional(static function () use ($gatewayId, $marks, $coinNames) {
            $gatewayId ??= self::gateway()?->id;
            if ($gatewayId === null) {
                $fields = ['icons' => json_encode($marks, JSON_THROW_ON_ERROR)];
                if ($coinNames !== null) {
                    $fields['coin_names'] = (int) $coinNames;
                }
                self::save($fields);
                return;
            }
            $gateway = Host::row(self::GATEWAYS . ' AND id = ? FOR UPDATE', [$gatewayId])
                ?? throw new \FOSSBilling\InformationException('TLY Pay gateway not found.', [], 404);
            $config = json_decode($gateway->config ?: '{}', true, flags: JSON_THROW_ON_ERROR) ?? [];
            $config['tlypay_icons'] = $marks;
            if ($coinNames !== null) {
                $config['tlypay_coin_names'] = $coinNames;
            }
            Host::db()->update('pay_gateway', ['config' => json_encode($config, JSON_THROW_ON_ERROR)], ['id' => $gatewayId]);
        });
    }

    public static function appearance(?object $gateway = null): array
    {
        $gateway ??= self::gateway();
        $settings = self::get();
        $config = json_decode($gateway->config ?? '{}', true) ?? [];
        $assets = (new ConnectionRepository)->paymentAssets();
        // Existing installations keep their selection until this gateway is customized.
        $saved = $config['tlypay_icons'] ?? json_decode($settings->icons ?? 'null', true);
        $selection = CheckoutIcons::selection(is_array($saved) ? CheckoutIcons::sanitize($saved) : null, $assets);
        return [
            'title' => $gateway->name ?? 'TLY Pay',
            'options' => CheckoutIcons::options($assets, $selection),
            'selection' => $selection,
            'shown' => CheckoutIcons::shown($assets, $selection),
            'labels' => CheckoutIcons::named($assets, $selection),
            'coinNames' => (bool) ($config['tlypay_coin_names'] ?? $settings->coin_names),
        ];
    }
}
