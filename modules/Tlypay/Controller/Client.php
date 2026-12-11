<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Controller;

use Box\Mod\Tlypay\Core\{Checkout, CheckoutIcons, ConnectionRepository, Host, Settings, Webhook};
use FOSSBilling\Http\CookieNames;
use Symfony\Component\HttpFoundation\Response;

final class Client extends ModuleController
{
    public function register(\Box_App &$app): void
    {
        if (!Host::service('extension')->isExtensionActive('mod', 'tlypay')) {
            return;
        }
        $app->get('/tlypay/connect/return', 'consentReturn', [], self::class);
        $app->get('/tlypay/preview', 'preview', [], self::class);
        $app->post('/tlypay/webhook', 'webhook', [], self::class);
    }

    public function webhook(\Box_App $app): Response
    {
        $request = $app->getRequest();
        $body = stream_get_contents($request->getContent(true), 65537);
        if ($body === false || strlen($body) > 65536) {
            return new Response('', 413);
        }
        $headers = [];
        foreach ($request->headers->all() as $key => $values) {
            if (count($values) === 1) {
                $headers[$key] = $values[0];
            }
        }
        [$status, $bytes, $headers] = (new Webhook)->receive($body, $headers, time());
        return new Response($bytes, $status, $headers + ['Cache-Control' => 'no-store']);
    }

    public function preview(\Box_App $app): Response
    {
        Host::staff();
        $query = $app->getRequest()->query;
        $appearance = Settings::appearance(Settings::gateway($query->getInt('gateway_id') ?: null));
        if ($query->getBoolean('edit')) {
            $marks = CheckoutIcons::sanitize($query->all('marks'));
            $assets = (new ConnectionRepository)->paymentAssets();
            $appearance['shown'] = CheckoutIcons::shown($assets, $marks);
            $appearance['labels'] = CheckoutIcons::named($assets, $marks);
            $appearance['coinNames'] = $query->getBoolean('names');
        }
        return $app->renderResponse('mod_tlypay_preview', ['option' => Checkout::option($appearance)], 200,
            ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex', 'X-Frame-Options' => 'SAMEORIGIN']);
    }

    public function consentReturn(\Box_App $app): Response
    {
        $request = $app->getRequest();
        // index.php has already started a session. When Strict withheld the staff cookie,
        // suppress the new anonymous session cookie before returning a same-site form.
        if (!$request->cookies->has(CookieNames::SESSION)) {
            $cookies = preg_grep('/^Set-Cookie:/i', headers_list());
            header_remove('Set-Cookie');
            foreach ($cookies as $cookie) {
                if (!str_starts_with(strtolower($cookie), 'set-cookie: ' . CookieNames::SESSION . '=')) {
                    header($cookie, false);
                }
            }
        }
        $form = '<form method="post" action="' . Checkout::escape(Host::$di['url']->adminLink('tlypay/connect/finish')) . '">';
        foreach (['state', 'code'] as $key) {
            $form .= '<input type="hidden" name="' . $key . '" value="' . Checkout::escape($request->query->getString($key)) . '">';
        }
        $nonce = base64_encode(random_bytes(18));
        return new Response('<!doctype html><html lang="en"><meta charset="utf-8"><title>TLY Pay connection</title>'
            . $form . '<button>Return to TLY Pay settings</button></form><script nonce="' . $nonce . '">document.forms[0].submit()</script></html>',
            200, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; form-action 'self'; script-src 'nonce-$nonce'; base-uri 'none'; frame-ancestors 'none'"]);
    }
}
