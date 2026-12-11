<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

use Symfony\Component\HttpFoundation\{InputBag, RedirectResponse, Response};

final class Consent
{
    public static function handle(string $action, InputBag $input, int $admin): Response
    {
        $session = Host::$di['session'];
        $cipher = Host::$di['crypt'];
        $encrypted = $session->get('tlypay_approval');
        $pending = $encrypted ? json_decode($cipher->decrypt($encrypted), true, flags: JSON_THROW_ON_ERROR) : [];
        $repo = new ConnectionRepository;
        $flow = new ConnectFlow($repo, new ConnectionService($repo), $pending);
        $currency = Host::currency();
        $popup = $input->getBoolean('popup');
        $attempt = $pending[ConnectFlow::SESSION_KEY]['attempt'] ?? null;
        if ($action === 'start') {
            $attempt = $input->getString('attempt');
            $attempt = preg_match('/\A[0-9a-f-]{36}\z/D', $attempt) ? $attempt : null;
            try {
                $url = $flow->start($admin, SYSTEM_URL, $currency, $popup, time());
                $pending[ConnectFlow::SESSION_KEY]['attempt'] = $attempt;
            } catch (ConnectionError $e) {
                $result = ['result' => $e->publicCode, 'retry' => '', 'popup' => $popup];
            }
        } elseif ($action === 'retry') {
            $result = $flow->retry($admin, $input->getString('state'), SYSTEM_URL, $currency, time());
            $result['popup'] = false;
        } else {
            $result = $flow->complete($admin, $input->getString('state'), $input->getString('code'), SYSTEM_URL, $currency, time());
        }
        if (($pending[ConnectFlow::SESSION_KEY]['expires_at'] ?? 0) > time()) {
            $session->set('tlypay_approval', $cipher->encrypt(json_encode($pending, JSON_THROW_ON_ERROR)));
        } else {
            $session->delete('tlypay_approval');
        }
        $headers = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
        if (isset($url)) {
            return new RedirectResponse($url, 303, $headers);
        }
        $url = Host::$di['url']->adminLink('tlypay/settings', ['tly_result' => $result['result'], 'tly_retry' => $result['retry']]);
        if ($result['popup'] === false) {
            return new RedirectResponse($url, 303, $headers);
        }
        $message = Checkout::json(['type' => ConnectFlow::RESULT_TYPE, 'result' => $result['result'],
            'retry' => $result['retry'], 'attempt' => $result['popup'] ? $attempt : null]);
        return new Response('<!doctype html><html lang="en"><meta charset="utf-8"><title>TLY Pay connection</title>'
            . '<a href="' . Checkout::escape($url) . '">Return to settings</a><script>const message=' . $message . ';'
            . 'if(message.attempt){try{new BroadcastChannel(' . Checkout::json(ConnectFlow::CHANNEL) . ').postMessage(message)}catch{}'
            . 'try{localStorage.setItem(message.type,JSON.stringify({...message,at:Date.now()}))}catch{}}'
            . 'window.close();setTimeout(()=>location.replace(' . Checkout::json($url) . '),400);</script></html>', 200, $headers);
    }
}
