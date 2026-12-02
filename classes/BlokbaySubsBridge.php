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

    /**
     * Keys in use: the ones saved in this module or, when its secret key is empty, those of the Blokbay payment module.
     *
     * @param string $prefix configuration prefix of the module (BLOKBAYSUBS...)
     *
     * @return array secret, public, base, own (bool), secrets (webhook signing secrets to try)
     */
    public static function keys($prefix)
    {
        $own = trim((string) Configuration::get($prefix . '_SECRET_KEY'));
        $gwSecret = trim((string) Configuration::get(self::GATEWAY['secret']));
        $useOwn = $own !== '' || $gwSecret === '';
        $secrets = [];
        foreach ([(string) Configuration::get($prefix . '_WEBHOOK_SECRET'), (string) Configuration::get(self::GATEWAY['whsec'])] as $s) {
            $s = trim($s);
            if ($s !== '' && !in_array($s, $secrets, true)) {
                $secrets[] = $s;
            }
        }

        return [
            'secret' => $useOwn ? $own : $gwSecret,
            'public' => trim((string) Configuration::get($useOwn ? $prefix . '_PUBLIC_KEY' : self::GATEWAY['public'])),
            'base' => self::cleanBaseUrl((string) Configuration::get($useOwn ? $prefix . '_BASE_URL' : self::GATEWAY['base'])),
            'own' => $useOwn,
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
