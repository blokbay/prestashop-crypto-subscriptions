<?php

/**
 * Blokbay Crypto Subscriptions for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_') && !defined('BLOKBAY_TEST')) {
    exit;
}

/**
 * Helpers shared by the Blokbay modules (same code in each module, only the class name changes):
 * keys (own or those of the Blokbay payment module), webhook check, texts in the language of a customer.
 *
 * Blokbay has ONE webhook URL per account. When the Blokbay payment module ("blokbay") is installed its URL stays in the Blokbay
 * dashboard: every Blokbay module reads the events sent to it (hook actionDispatcher) and applies only its own payments.
 */
class BlokbaySubsBridge
{
    /** Configuration keys of the Blokbay payment module (classes/BlokbayApi.php in the "blokbay" module). */
    public const GATEWAY = ['secret' => 'BLOKBAY_SECRET_KEY', 'public' => 'BLOKBAY_PUBLIC_KEY', 'whsec' => 'BLOKBAY_WEBHOOK_SECRET', 'base' => 'BLOKBAY_BASE_URL'];

    /** Configuration prefix => technical name of every Blokbay module that can hold the keys of the shop (one Blokbay account, one key). */
    public const SOURCES = ['BLOKBAY' => 'blokbay', 'BLOKBAYSUBS' => 'blokbaysubscriptions', 'BLOKBAYTICKETS' => 'blokbaytickets', 'BLOKBAYDONATIONS' => 'blokbaydonations'];

    /**
     * Keys in use: the ones saved in this module or, when its secret key is empty, those of the first other Blokbay module that
     * has them (the Blokbay payment module first): a shop has ONE Blokbay account, so the modules share its connection.
     *
     * @param string $prefix configuration prefix of the module (BLOKBAYSUBS...)
     *
     * @return array secret, public, base, own (bool), source (technical name of the module the keys come from), secrets (webhook signing secrets to try)
     */
    public static function keys($prefix)
    {
        $own = trim((string) Configuration::get($prefix . '_SECRET_KEY'));
        $from = $prefix;
        $secret = $own;
        if ($own === '') {
            foreach (self::SOURCES as $p => $name) {
                $s = $p === $prefix ? '' : trim((string) Configuration::get($p . '_SECRET_KEY'));
                if ($s !== '') {
                    $from = $p;
                    $secret = $s;
                    break;
                }
            }
        }
        $useOwn = $from === $prefix;
        $secrets = [];
        $whsecs = [(string) Configuration::get($prefix . '_WEBHOOK_SECRET')];
        foreach (array_keys(self::SOURCES) as $p) {
            if ($p !== $prefix) {
                $whsecs[] = (string) Configuration::get($p . '_WEBHOOK_SECRET');
            }
        }
        foreach ($whsecs as $s) {
            $s = trim($s);
            if ($s !== '' && !in_array($s, $secrets, true)) {
                $secrets[] = $s;
            }
        }

        return [
            'secret' => $secret,
            'public' => trim((string) Configuration::get($from . '_PUBLIC_KEY')),
            'base' => self::cleanBaseUrl((string) Configuration::get($from . '_BASE_URL')),
            'own' => $useOwn,
            'source' => $useOwn ? '' : self::SOURCES[$from],
            'secrets' => $secrets,
        ];
    }

    /**
     * True when the secret key in use comes from the Blokbay payment module.
     */
    public static function usesGatewayKeys($prefix)
    {
        $k = self::keys($prefix);

        return !$k['own'] && $k['secret'] !== '';
    }

    /**
     * API address on https (http only for a local test server); the default address otherwise.
     */
    public static function cleanBaseUrl($value)
    {
        $value = trim((string) $value);
        $parts = parse_url($value);
        if ($value === '' || !is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            return 'https://blokbay.com';
        }
        $local = in_array($parts['host'], ['localhost', '127.0.0.1'], true);
        if ($parts['scheme'] !== 'https' && !($local && $parts['scheme'] === 'http')) {
            return 'https://blokbay.com';
        }

        return rtrim($value, '/');
    }

    /**
     * Only the characters of a Blokbay key (sk_live_..., pk_live_..., whsec_...).
     */
    public static function cleanKey($value)
    {
        return substr(preg_replace('/[^A-Za-z0-9_]/', '', (string) $value), 0, 200);
    }

    /**
     * Checks a webhook request with every known signing secret and the public key of the account.
     *
     * @return array ['ok' => bool, 'error' => string, 'event' => array, 'raw' => array decoded payment]
     */
    public static function verify($raw, $header, $prefix, $now = null)
    {
        $k = self::keys($prefix);
        $signed = false;
        foreach ($k['secrets'] as $secret) {
            if (BlokbaySubsApi::verifySignature($raw, $header, $secret, $now)) {
                $signed = true;
                break;
            }
        }
        if (!$signed) {
            return ['ok' => false, 'error' => 'bad signature'];
        }
        $event = json_decode((string) $raw, true);
        if (!is_array($event) || empty($event['type']) || !is_string($event['type'])) {
            return ['ok' => false, 'error' => 'bad payload'];
        }
        if ($k['public'] !== '' && (!isset($event['account']) || !is_string($event['account']) || !hash_equals($k['public'], $event['account']))) {
            return ['ok' => false, 'error' => 'other account'];
        }

        return ['ok' => true, 'error' => '', 'event' => $event, 'payment' => isset($event['data']) && is_array($event['data']) ? $event['data'] : []];
    }

    /**
     * True for the webhook controller of any Blokbay module (the payment module or one of the others).
     */
    public static function isBlokbayWebhook($controllerClass)
    {
        return (bool) preg_match('/^Blokbay[a-z]*WebhookModuleFrontController$/i', (string) $controllerClass);
    }

    public static function rawBody()
    {
        return (string) Tools::file_get_contents('php://input');
    }

    public static function signatureHeader()
    {
        return isset($_SERVER['HTTP_BLOKBAY_SIGNATURE']) ? (string) $_SERVER['HTTP_BLOKBAY_SIGNATURE'] : '';
    }

    /**
     * Valid Blokbay payment id.
     */
    public static function validPaymentId($id)
    {
        return is_string($id) && (bool) preg_match('/^gp_[a-z0-9]{6,64}$/', $id);
    }

    /**
     * Address of the payment page returned by the API: only http(s) (http only for a local test server).
     */
    public static function paymentPageUrl($url)
    {
        $parts = parse_url((string) $url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            return '';
        }
        if ($parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1'], true))) {
            return (string) $url;
        }

        return '';
    }

    /**
     * Text of the module in a language (ISO code of PrestaShop), from the module translation files, without HTML escaping.
     * In the language of the page the PrestaShop translation (with the changes made in the back office) is used.
     */
    public static function text(Module $module, $string, $iso = null)
    {
        $context = Context::getContext();
        $current = isset($context->language) && $context->language ? (string) $context->language->iso_code : '';
        if ($iso === null || $iso === '' || $iso === $current) {
            return html_entity_decode($module->l($string), ENT_QUOTES, 'UTF-8');
        }
        $dict = self::dictionary($module->name, $iso);
        $key = strtolower('<{' . $module->name . '}prestashop>' . $module->name) . '_' . md5(preg_replace("/\\\*'/", "\'", $string));

        return isset($dict[$key]) && $dict[$key] !== '' ? stripslashes($dict[$key]) : $string;
    }

    /**
     * Translations of a module for one language, read from translations/<iso>.php without including it (PrestaShop includes these
     * files once per request with include_once and keeps one language at a time).
     */
    private static function dictionary($moduleName, $iso)
    {
        static $cache = [];
        $iso = preg_replace('/[^a-z]/', '', strtolower((string) $iso));
        if (isset($cache[$moduleName][$iso])) {
            return $cache[$moduleName][$iso];
        }
        $out = [];
        $file = _PS_MODULE_DIR_ . $moduleName . '/translations/' . $iso . '.php';
        if ($iso !== '' && is_file($file)) {
            $src = (string) Tools::file_get_contents($file);
            if (preg_match_all('/^\$_MODULE\[\'([^\']+)\'\] = \'((?:[^\'\\\\]|\\\\.)*)\';$/m', $src, $m, PREG_SET_ORDER)) {
                foreach ($m as $row) {
                    $out[$row[1]] = preg_replace('/\\\\([\'\\\\])/', '$1', $row[2]);
                }
            }
        }
        $cache[$moduleName][$iso] = $out;

        return $out;
    }

    /**
     * Webhooks read at the address of another Blokbay module are applied before that page is built (hook actionDispatcher): the
     * currency and the country of the context, needed by PrestaShop to change the state of an order, are taken from the order.
     */
    public static function prepareContext(Order $order)
    {
        $context = Context::getContext();
        if (!isset($context->currency) || !Validate::isLoadedObject($context->currency)) {
            $context->currency = new Currency((int) $order->id_currency);
        }
        if (!isset($context->country) || !Validate::isLoadedObject($context->country)) {
            $context->country = new Country((int) Configuration::get('PS_COUNTRY_DEFAULT'));
        }
    }

    /* One-click connection ("Connect with Blokbay", wallet-only start, status panel) */

    /**
     * Where the Blokbay connection of this module lives:
     * own = keys saved here (connected here or typed by hand), or none yet and no other Blokbay module installed (connect here);
     * borrow = this module uses the keys of another Blokbay module that is already connected;
     * delegate = no keys anywhere but the Blokbay payment module is installed: connect there once, every module shares it.
     * A second connection would replace the key of the account and switch off the one of the other module.
     *
     * @return string own, borrow or delegate
     */
    public static function connectMode($prefix)
    {
        $k = self::keys($prefix);
        if (!$k['own']) {
            return 'borrow';
        }
        if ($k['secret'] === '' && Module::isInstalled('blokbay')) {
            return 'delegate';
        }

        return 'own';
    }

    /**
     * Connection helper in the language of the employee (the translations of the variants br, mx and qc are those of pt, es, fr).
     *
     * @return BlokbaySubsConnect
     */
    public static function connectCore($prefix)
    {
        $context = Context::getContext();
        $iso = isset($context->employee) && $context->employee ? (string) Language::getIsoById((int) $context->employee->id_lang) : '';
        $map = ['br' => 'pt', 'mx' => 'es', 'qc' => 'fr'];
        $k = self::keys($prefix);

        return new BlokbaySubsConnect($k['base'], isset($map[$iso]) ? $map[$iso] : $iso);
    }

    /**
     * Address of the configuration page of a Blokbay module (absolute, with the token of the administrator).
     */
    public static function configureUrl($moduleName, array $params = [])
    {
        $url = Context::getContext()->link->getAdminLink('AdminModules', true) . '&configure=' . rawurlencode($moduleName);
        foreach ($params as $k => $v) {
            $url .= '&' . rawurlencode($k) . '=' . rawurlencode((string) $v);
        }

        return $url;
    }

    public static function siteUrl()
    {
        return rtrim((string) Context::getContext()->shop->getBaseURL(true), '/');
    }

    private static function siteHost()
    {
        $parts = parse_url(self::siteUrl());

        return (isset($parts['host']) ? $parts['host'] : '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Server switch of the connection, kept 6 hours when on and 15 minutes when off or unreachable.
     *
     * @return array connect, express
     */
    private static function connectStatus($prefix, BlokbaySubsConnect $connect)
    {
        $cached = json_decode((string) Configuration::get($prefix . '_CONNECT_STATUS'), true);
        if (is_array($cached) && isset($cached['base'], $cached['t']) && $cached['base'] === $connect->base()
            && (int) $cached['t'] > time() - (!empty($cached['connect']) ? 21600 : 900)) {
            return $cached;
        }
        $status = $connect->status() + ['base' => $connect->base(), 't' => time()];
        Configuration::updateValue($prefix . '_CONNECT_STATUS', json_encode($status));

        return $status;
    }

    /**
     * Saves the keys of a new connection in this module (the other Blokbay modules read them from here when they have none).
     */
    private static function saveKeys($prefix, array $keys, $via)
    {
        Configuration::updateValue($prefix . '_SECRET_KEY', $keys['secret_key']);
        Configuration::updateValue($prefix . '_PUBLIC_KEY', $keys['public_key']);
        Configuration::updateValue($prefix . '_WEBHOOK_SECRET', $keys['webhook_secret']);
        Configuration::updateValue($prefix . '_CONNECTED', json_encode(['email' => $keys['email'], 'via' => $via, 'time' => time()]));
        foreach (array_keys(self::SOURCES) as $p) {
            Configuration::deleteByName($p . '_WEBHOOK_SEEN');
        }
    }

    private static function back(Module $module, $result)
    {
        Tools::redirectAdmin(self::configureUrl($module->name, ['blokbay_connect' => $result]));
        exit;
    }

    /**
     * Unix time of the last signed event received by any Blokbay module of this shop (0 if none).
     */
    public static function lastEvent()
    {
        $last = 0;
        foreach (array_keys(self::SOURCES) as $p) {
            $last = max($last, (int) Configuration::get($p . '_WEBHOOK_SEEN'));
        }

        return $last;
    }

    /**
     * Random value kept only in the browser of the employee who starts a connection (HttpOnly; Lax: sent on the return from Blokbay).
     */
    private static function browserCookie($name, $value, $expires)
    {
        setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => Tools::usingSecureMode(), 'httponly' => true, 'samesite' => 'Lax']);
    }

    /**
     * Start, return and wallet-only actions of the connection. They run on the configuration page of the module, which PrestaShop
     * opens only for an administrator with the right on modules and with the token of the page; the return from Blokbay is also
     * tied to the one-time state saved for this employee and for the browser session that started it. Modules that borrow the keys of another module ignore these actions.
     */
    public static function connectActions(Module $module, $prefix, $platform)
    {
        $action = (string) Tools::getValue('blokbay_action');
        if ($action === '' || self::connectMode($prefix) !== 'own') {
            return;
        }
        $connect = self::connectCore($prefix);
        $employee = (int) Context::getContext()->employee->id;
        $webhook = Context::getContext()->link->getModuleLink($module->name, 'webhook', [], true);
        $cookie = 'blokbay_cs_' . strtolower($prefix);
        if ($action === 'start') {
            $browser = bin2hex(random_bytes(32));
            self::browserCookie($cookie, $browser, time() + 1800);
            $state = BlokbaySubsConnect::newState() + ['employee' => $employee, 'browser' => hash('sha256', $browser)];
            Configuration::updateValue($prefix . '_CONNECT_STATE', json_encode($state));
            Tools::redirect($connect->connectUrl([
                'site' => self::siteUrl(),
                'return' => self::configureUrl($module->name, ['blokbay_action' => 'finish']),
                'webhook' => $webhook,
                'platform' => $platform,
                'state' => $state['state'],
                'verifier' => $state['verifier'],
            ]));
            exit;
        }
        if ($action === 'finish') {
            $saved = json_decode((string) Configuration::get($prefix . '_CONNECT_STATE'), true);
            Configuration::deleteByName($prefix . '_CONNECT_STATE');
            if (is_array($saved) && (int) (isset($saved['employee']) ? $saved['employee'] : 0) !== $employee) {
                $saved = null;
            }
            // Only the browser session that started the connection can finish it.
            $browser = isset($_COOKIE[$cookie]) ? (string) $_COOKIE[$cookie] : '';
            if (is_array($saved) && ($browser === '' || !hash_equals((string) (isset($saved['browser']) ? $saved['browser'] : ''), hash('sha256', $browser)))) {
                $saved = null;
            }
            self::browserCookie($cookie, '', 1);
            $check = BlokbaySubsConnect::checkReturn($saved, (string) Tools::getValue('state'), (string) Tools::getValue('code'), (string) Tools::getValue('error'));
            if ($check !== 'ok') {
                self::back($module, $check);
            }
            $res = $connect->token((string) Tools::getValue('code'), (string) $saved['verifier']);
            if (empty($res['secret_key'])) {
                self::back($module, 'failed');
            }
            self::saveKeys($prefix, $res, 'connect');
            self::back($module, 'connected');
        }
        if ($action === 'express' && Tools::isSubmit('blokbay_wallet')) {
            $res = $connect->express([
                'site' => self::siteUrl(),
                'email' => (string) Tools::getValue('blokbay_email'),
                'wallet' => (string) Tools::getValue('blokbay_wallet'),
                'platform' => $platform,
                'webhook' => $webhook,
            ]);
            if (empty($res['secret_key'])) {
                self::back($module, isset($res['error']) ? $res['error'] : 'failed');
            }
            self::saveKeys($prefix, $res, 'express');
            self::back($module, 'activated');
        }
    }

    /**
     * Status panel and "Connect with Blokbay" box shown above the settings: the connection of this module, or (modules that share the
     * connection of another Blokbay module) the status of that account and a link to the module where it is managed.
     *
     * @return string
     */
    public static function connectHtml(Module $module, $prefix)
    {
        $mode = self::connectMode($prefix);
        $connect = self::connectCore($prefix);
        $k = self::keys($prefix);
        $result = (string) Tools::getValue('blokbay_connect');
        $result = preg_match('/^[a-z_]{1,20}$/', $result) ? $result : '';
        $html = '';
        $manage = '';
        $manageUrl = '';
        if ($mode !== 'own') {
            $target = $mode === 'borrow' ? $k['source'] : 'blokbay';
            $other = Module::getInstanceByName($target);
            $label = $other && !empty($other->displayName) ? $other->displayName : $target;
            $manageUrl = self::configureUrl($target);
            $manage = '<div id="blokbay-connect-shared" style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #b8935a;padding:14px 20px;max-width:760px;margin:0 0 14px"><p style="margin:0 0 10px">'
                . htmlspecialchars(sprintf($module->t('This module uses the Blokbay connection of another Blokbay module (%s): connect or reconnect your account there, once for all.'), $label), ENT_QUOTES, 'UTF-8')
                . '</p><p style="margin:0"><a class="btn btn-primary button action-primary" id="blokbay-connect-open" href="' . htmlspecialchars($manageUrl, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars(sprintf($module->t('Open the settings of %s'), $label), ENT_QUOTES, 'UTF-8') . '</a></p></div>';
        }
        if ($k['secret'] !== '') {
            $acc = $connect->account($k['secret']);
            if (isset($acc['_code']) && 200 === (int) $acc['_code']) {
                Configuration::updateValue($prefix . '_COINS', json_encode(BlokbaySubsConnect::coins($acc)));
            }
            $start = self::configureUrl($module->name, ['blokbay_action' => 'start']);
            $status = self::connectStatus($prefix, $connect);
            $again = $mode === 'own' ? (!empty($status['connect']) ? $start : $connect->base() . '/dashboard/gateway#keys') : $manageUrl;
            $html .= $connect->statusPanel($acc, self::lastEvent(), self::siteHost(), $again);
        }
        if ($mode !== 'own') {
            return $html . $manage;
        }
        $status = self::connectStatus($prefix, $connect);
        $info = json_decode((string) Configuration::get($prefix . '_CONNECTED'), true);
        $employee = Context::getContext()->employee;

        return $html . $connect->box($k['secret'] !== '', is_array($info) && !empty($info['email']) ? (string) $info['email'] : '', $status, self::configureUrl($module->name, ['blokbay_action' => 'start']), [
            'action' => self::configureUrl($module->name, ['blokbay_action' => 'express']),
            'fields' => '',
            'email' => $employee ? (string) $employee->email : '',
        ], $result);
    }

    /**
     * Coins the Blokbay account can receive, saved by the status panel (empty until the settings page has been opened).
     *
     * @return array
     */
    public static function coins($prefix)
    {
        foreach (array_merge([$prefix], array_keys(self::SOURCES)) as $p) {
            $coins = json_decode((string) Configuration::get($p . '_COINS'), true);
            if (is_array($coins) && $coins) {
                return $coins;
            }
        }

        return [];
    }

    /**
     * Text of the payment method with only the coins the account can receive.
     */
    public static function onlyMyCoins($prefix, $text)
    {
        return BlokbaySubsConnect::onlyMyCoins($text, self::coins($prefix));
    }

    /**
     * Amount with the currency, for display (locale of PrestaShop when available).
     */
    public static function money($amount, $iso)
    {
        try {
            $locale = Context::getContext()->getCurrentLocale();
            if ($locale) {
                return (string) $locale->formatPrice((float) $amount, (string) $iso);
            }
        } catch (Throwable $e) {
            // Falls back to the plain format below.
        }

        return BlokbaySubsApi::amount($amount, $iso) . ' ' . $iso;
    }

    /**
     * Order state "Awaiting crypto payment (Blokbay)": the one of the Blokbay payment module when present, otherwise a new one.
     *
     * @return int
     */
    public static function awaitingState(Module $module, $confKey)
    {
        foreach ([(int) Configuration::get($confKey), (int) Configuration::get('BLOKBAY_OS_AWAITING')] as $id) {
            if ($id) {
                $state = new OrderState($id);
                if (Validate::isLoadedObject($state) && !$state->deleted) {
                    Configuration::updateValue($confKey, $id);

                    return $id;
                }
            }
        }
        $state = new OrderState();
        $state->name = [];
        foreach (Language::getLanguages(false) as $lang) {
            $state->name[$lang['id_lang']] = 'Awaiting crypto payment (Blokbay)';
        }
        $state->module_name = $module->name;
        $state->color = '#4169E1';
        $state->send_email = false;
        $state->logable = false;
        $state->unremovable = true;
        if (!$state->add()) {
            return 0;
        }
        Configuration::updateValue($confKey, (int) $state->id);

        return (int) $state->id;
    }
}
