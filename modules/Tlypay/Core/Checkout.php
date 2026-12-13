<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

final class Checkout
{
    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    }

    public static function assets(): string
    {
        return rtrim(SYSTEM_URL, '/') . '/modules/Tlypay/assets/';
    }

    public static function assetUrl(string $file): string
    {
        return self::assets() . $file . '?v=' . Version::NUMBER;
    }

    public static function option(array $appearance): string
    {
        $html = '<div data-tly-option><strong>' . self::escape($appearance['title']) . '</strong>';
        foreach ($appearance['shown'] as $coin) {
            $html .= ' <img width="22" height="22" src="' . self::escape(self::assetUrl('images/coins/' . $coin['file']))
                . '" alt="' . self::escape($coin['label']) . '">';
        }
        if ($appearance['coinNames']) {
            $labels = $appearance['labels'];
            $last = array_pop($labels);
            $names = $labels ? implode(', ', $labels) . ' and ' . $last : $last;
            $html .= '<p>' . ($appearance['labels'] ? 'Pay with ' . self::escape($names) . '.'
                : 'Pay with supported crypto assets through TLY Pay Checkout.') . '</p>';
        }
        return $html . '</div>';
    }

    public static function render(object $intent): string
    {
        $hosted = HostedCheckoutUrl::build($intent->payment_id);
        $return = json_decode($intent->request_json, true, flags: JSON_THROW_ON_ERROR)['return_url'];
        $option = self::option(Settings::appearance(Settings::gateway((int) $intent->gateway_id)));
        $link = '<a class="text-nowrap" id="tlypay-fb-hosted" referrerpolicy="no-referrer" href="' . self::escape($hosted) . '">Continue on TLY Pay</a>';
        if (!PaymentIntent::embedded($intent->request_json)) {
            return $option . $link . '<script>location.assign(' . self::json($hosted) . ');</script>';
        }
        $widget = ['scriptUrl' => ReleaseConfig::widgetScriptUrl(), 'timeoutMs' => ReleaseConfig::widgetActionTimeoutSecs() * 1000,
            'returnUrl' => $return, 'paidStatuses' => ['paid', 'overpaid']];
        $widget['opening'] = __trans('Opening payment window...');
        return '<link rel="preload" as="script" referrerpolicy="no-referrer" href="' . self::escape($widget['scriptUrl']) . '">'
            . $option . '<p role="status" id="tlypay-fb-closed" hidden></p>'
            . '<div class="d-flex flex-wrap align-items-center gap-3 mt-3">'
            . '<button type="button" class="btn btn-primary" id="tlypay-fb-open">Open payment window</button> ' . $link
            . '<a class="text-nowrap" href="' . self::escape($return) . '">Back to invoice</a></div>'
            . '<script>window.tlypayFOSSBillingEmbedded=' . self::json($widget) . ';</script>'
            . '<script src="' . self::escape(self::assetUrl('checkout-embedded.js')) . '"></script>';
    }
}
