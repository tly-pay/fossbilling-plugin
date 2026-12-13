<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Controller;

use Box\Mod\Tlypay\Core\{Checkout, CheckoutIcons, ConnectFlow, ConnectionRepository, ConnectionService,
    Consent, CurlTransport, Feedback, Host, InvoiceMoney, PaymentIntent, Payments, PublicApi, ReleaseConfig, Settings, Version};
use Symfony\Component\HttpFoundation\{RedirectResponse, Response};

final class Admin extends ModuleController
{
    public function fetchNavigation(): array
    {
        if (!Host::service('staff')->hasPermission(null, 'tlypay', 'manage')) {
            return [];
        }
        return ['subpages' => [['location' => 'invoice', 'index' => 410, 'label' => 'TLY Pay',
            'uri' => Host::$di['url']->adminLink('tlypay'), 'class' => '']]];
    }

    public function register(\Box_App &$app): void
    {
        if (!Host::service('extension')->isExtensionActive('mod', 'tlypay')) {
            return;
        }
        Host::service('tlypay')->syncVersion();
        $app->get('/tlypay', 'orders', [], self::class);
        $app->get('/tlypay/settings', 'settings', [], self::class);
        $app->post('/tlypay/save', 'save', [], self::class);
        $app->post('/tlypay/connect/finish', 'finish', [], self::class);
    }

    private function page(\Box_App $app, string $tab, array $data): string
    {
        $repo = new ConnectionRepository;
        $connection = $repo->getStored();
        $url = Host::$di['url'];
        $session = Host::$di['session'];
        $message = $session->get('tlypay_message');
        $session->delete('tlypay_message');
        $settingsUrl = $url->adminLink('tlypay/settings');
        $status = match (true) {
            !$repo->configured() => 'Disconnected',
            !$connection->ready => 'Store needs attention',
            !$connection->payments_ready => 'Connect a wallet to receive payments',
            default => 'Connected',
        };
        return $app->render('mod_tlypay_account', $data + [
            'tab' => $tab, 'assets' => Checkout::assets(), 'assetVersion' => Version::NUMBER,
            'ordersUrl' => $url->adminLink('tlypay'),
            'settingsUrl' => $settingsUrl, 'saveUrl' => $url->adminLink('tlypay/save'),
            'complete' => ReleaseConfig::complete(), 'connected' => $repo->configured(), 'status' => $status,
            'console' => ReleaseConfig::consoleOrigin(), 'storeName' => $connection?->display_name,
            'domain' => $connection?->merchant_domain, 'message' => $message,
            'connectConfig' => Checkout::json(['settingsUrl' => $settingsUrl, 'resultType' => ConnectFlow::RESULT_TYPE,
                'storageKey' => ConnectFlow::STORAGE_KEY, 'channel' => ConnectFlow::CHANNEL, 'windowName' => ConnectFlow::WINDOW_NAME,
                'ttl' => ReleaseConfig::connectionTtlSecs(), 'features' => 'popup,width=650,height=760']),
        ]);
    }

    public function orders(\Box_App $app): string
    {
        Host::staff();
        $query = $app->getRequest()->query;
        $page = max(1, min(100000000, $query->getInt('page', 1)));
        $states = ['open', 'partially_paid', 'paid', 'overpaid', 'cancelled', 'expired', 'review_required'];
        $filter = $query->getString('status');
        $params = in_array($filter, $states, true) ? [$filter] : [];
        $where = $params ? ' WHERE status = ?' : '';
        $rows = Host::rows("SELECT * FROM tlypay_payments$where ORDER BY id DESC LIMIT 26 OFFSET " . (($page - 1) * 25), $params);
        $more = count($rows) > 25;
        $rows = array_slice($rows, 0, 25);
        $repo = new ConnectionRepository;
        $store = $repo->getStored();
        $isForeign = static fn ($row) => $store && $store->store_id !== ''
            && ($row->store_id !== $store->store_id || $row->api_origin !== $store->api_origin);
        foreach ($rows as $row) {
            $row->foreign_store = $isForeign($row);
            $row->amount = InvoiceMoney::fromRaw($row->amount_raw, (int) $row->source_decimals);
            $row->mode = PaymentIntent::embedded($row->request_json) ? 'Embedded' : 'Hosted';
        }
        $detail = $query->getInt('attempt') ? Payments::find($query->getInt('attempt')) : null;
        if ($detail) {
            $detail->foreign_store = $isForeign($detail);
        }
        $historyPage = max(1, min(100000000, $query->getInt('history', 1)));
        $history = $detail?->payment_id ? Host::rows('SELECT * FROM tlypay_events WHERE payment_id = ? ORDER BY id DESC LIMIT 26 OFFSET '
            . (($historyPage - 1) * 25), [$detail->payment_id]) : [];
        $moreEvents = count($history) > 25;
        $history = array_slice($history, 0, 25);
        $live = null;
        $bound = $repo->getForExistingPayment();
        if ($detail?->payment_id && $bound && $bound->store_id === $detail->store_id && $bound->api_origin === $detail->api_origin) {
            try {
                $remote = (new PublicApi(new CurlTransport($bound->api_origin), $bound->api_key))->getPayment($detail->payment_id);
                $live = Payments::matches($detail, $remote) ? $remote['status'] : 'Association mismatch';
            } catch (\Throwable) {
                $live = 'Unavailable';
            }
        }
        return $this->page($app, 'orders', compact('rows', 'page', 'more', 'states', 'filter', 'detail', 'history', 'live', 'historyPage', 'moreEvents'));
    }

    public function settings(\Box_App $app): string
    {
        Host::staff();
        $repo = new ConnectionRepository;
        $service = new ConnectionService($repo);
        if ($service->checkDue(time())) {
            $service->refresh(SYSTEM_URL, Host::currency());
        }
        $error = $repo->getStored()?->last_err;
        $result = $app->getRequest()->query->getString('tly_result');
        $gateway = Settings::gateway($app->getRequest()->query->getInt('gateway_id') ?: null);
        return $this->page($app, 'settings', Settings::appearance($gateway) + [
            'gateways' => Settings::gateways(),
            'settings' => Settings::get(), 'error' => $error ? Feedback::message($error) : '',
            'result' => $result ? Feedback::message($result) : '', 'retry' => $app->getRequest()->query->getString('tly_retry'),
            'gatewayId' => $gateway?->id, 'previewUrl' => Host::$di['url']->link('tlypay/preview', ['gateway_id' => $gateway?->id]),
        ]);
    }

    public function finish(\Box_App $app): Response
    {
        return Consent::handle('finish', $app->getRequest()->request, Host::staff());
    }

    public function save(\Box_App $app): Response
    {
        $admin = Host::staff();
        $input = $app->getRequest()->request;
        $session = Host::$di['session'];
        $token = $session->get('csrf_token');
        if (!$token || !hash_equals($token, $input->getString('CSRFToken'))) {
            return new Response('Reload this page and try again.', 403);
        }
        $repo = new ConnectionRepository;
        $service = new ConnectionService($repo);
        $action = $input->getString('action');
        $url = Host::$di['url']->adminLink('tlypay/settings');
        $gatewayId = $input->getInt('gateway_id') ?: null;
        if ($gatewayId !== null) {
            Settings::gateway($gatewayId);
            $url = Host::$di['url']->adminLink('tlypay/settings', ['gateway_id' => $gatewayId]);
        }
        $message = 'Changes saved.';
        switch ($action) {
            case 'start':
            case 'retry':
                return Consent::handle($action, $input, $admin);
            case 'mode':
                $mode = $input->getString('mode');
                if (!in_array($mode, ['embedded', 'hosted'], true)) {
                    return new Response('Choose a checkout mode.', 400);
                }
                Settings::save(['mode' => $mode]);
                break;
            case 'site':
                $site = $input->getString('site');
                if (!in_array($site, ['standard', 'test'], true)) {
                    return new Response('Choose a TLY Pay site.', 400);
                }
                Host::db()->transactional(function () use ($service, $site) {
                    if (Settings::get(true)->site !== $site) {
                        $service->disconnect();
                        Settings::save(['site' => $site]);
                    }
                });
                $session->delete('tlypay_approval');
                break;
            case 'disconnect':
                if (!$input->getBoolean('confirm')) {
                    return new Response('Confirm disconnection.', 400);
                }
                $service->disconnect();
                $session->delete('tlypay_approval');
                break;
            case 'sync':
                $message = $service->syncIcons(SYSTEM_URL, Host::currency(), $gatewayId)
                    ? 'Store icons synchronized.' : 'The store could not be checked. Your icon selection was kept.';
                break;
            case 'appearance':
                $allowed = array_column(Settings::appearance(Settings::gateway($gatewayId))['options'], 'mark');
                $marks = array_values(array_intersect($allowed, CheckoutIcons::sanitize($input->all('icons'))));
                Settings::saveAppearance($gatewayId, $marks, $input->getBoolean('coin_names'));
                break;
            case 'reconcile':
                $row = Payments::find($input->getInt('attempt'));
                $url = Host::$di['url']->adminLink('tlypay', ['attempt' => $row->id]);
                try {
                    (new Payments)->reconcile($row);
                    $message = 'Payment checked.';
                } catch (\Throwable) {
                    $message = 'Payment could not be checked. Check the store connection and try again later.';
                }
                break;
            default:
                return new Response('Unknown action.', 400);
        }
        $session->set('tlypay_message', $message);
        return new RedirectResponse($url, 303);
    }
}
