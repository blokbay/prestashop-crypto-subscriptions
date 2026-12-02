<?php

/**
 * Blokbay Crypto Subscriptions for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/BlokbaySubsApi.php';
require_once __DIR__ . '/classes/BlokbaySubsBridge.php';
require_once __DIR__ . '/classes/BlokbaySubsConnect.php';
require_once __DIR__ . '/classes/BlokbaySubsSchedule.php';
require_once __DIR__ . '/classes/BlokbaySubsStore.php';

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

/**
 * Crypto subscriptions: products billed every week, month or year. The first period is paid at checkout; at every renewal the module
 * creates the renewal order and emails a "Pay now" link that always opens a valid Blokbay payment. Nothing is ever pulled from a
 * wallet: every renewal is paid by the customer, straight to the wallet of the shop (1% per payment).
 */
class Blokbaysubscriptions extends PaymentModule
{
    public const PREFIX = 'BLOKBAYSUBS';
    public const CONF = [
        'BLOKBAYSUBS_CONNECTED', 'BLOKBAYSUBS_WEBHOOK_SEEN', 'BLOKBAYSUBS_COINS', 'BLOKBAYSUBS_CONNECT_STATUS', 'BLOKBAYSUBS_CONNECT_STATE',
        'BLOKBAYSUBS_SECRET_KEY', 'BLOKBAYSUBS_PUBLIC_KEY', 'BLOKBAYSUBS_WEBHOOK_SECRET', 'BLOKBAYSUBS_BASE_URL',
        'BLOKBAYSUBS_INVOICE_DAYS', 'BLOKBAYSUBS_REMINDER_DAYS', 'BLOKBAYSUBS_GRACE_DAYS', 'BLOKBAYSUBS_EXPIRE_DAYS',
        'BLOKBAYSUBS_CRON_TOKEN', 'BLOKBAYSUBS_SHOP_UID', 'BLOKBAYSUBS_OS_AWAITING', 'BLOKBAYSUBS_LAST_RUN',
    ];
    public const HOOKS = [
        'paymentOptions', 'displayPaymentReturn', 'actionPresentPaymentOptions', 'actionOrderStatusPostUpdate',
        'displayCustomerAccount', 'displayProductAdditionalInfo', 'actionDispatcher', 'actionDispatcherAfter',
    ];
    public const RUN_EVERY = 3600;
    public const RUN_LIMIT = 50;

    /** @var array emails prepared in this request (read by the tests) */
    public static $sentMails = [];

    public function __construct()
    {
        $this->name = 'blokbaysubscriptions';
        $this->tab = 'payments_gateways';
        $this->version = '1.1.1';
        $this->author = 'Blokbay';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->controllers = ['pay', 'renew', 'account', 'webhook', 'cron'];
        $this->ps_versions_compliancy = ['min' => '1.7.6.0', 'max' => '9.99.99'];
        parent::__construct();
        $this->displayName = $this->l('Blokbay Crypto Subscriptions');
        $this->description = $this->l('Weekly, monthly or yearly plans paid in USDT, USDC, ETH, BTC or SOL. Every renewal is a payment link sent by email, paid straight to your wallet. 1% per payment, no monthly fee.');
        $this->confirmUninstall = $this->l('Remove the crypto subscriptions and their settings? Your orders are not deleted.');
    }

    public function install()
    {
        if (!parent::install() || !BlokbaySubsStore::install()) {
            return false;
        }
        foreach (self::HOOKS as $hook) {
            if (!$this->registerHook($hook)) {
                return false;
            }
        }
        Configuration::updateValue('BLOKBAYSUBS_BASE_URL', BlokbaySubsApi::DEFAULT_BASE);
        Configuration::updateValue('BLOKBAYSUBS_INVOICE_DAYS', 3);
        Configuration::updateValue('BLOKBAYSUBS_REMINDER_DAYS', '0, 3');
        Configuration::updateValue('BLOKBAYSUBS_GRACE_DAYS', 7);
        Configuration::updateValue('BLOKBAYSUBS_EXPIRE_DAYS', 14);
        Configuration::updateValue('BLOKBAYSUBS_CRON_TOKEN', bin2hex(random_bytes(16)));
        Configuration::updateValue('BLOKBAYSUBS_SHOP_UID', bin2hex(random_bytes(8)));

        return (bool) BlokbaySubsBridge::awaitingState($this, 'BLOKBAYSUBS_OS_AWAITING');
    }

    public function uninstall()
    {
        foreach (self::CONF as $key) {
            Configuration::deleteByName($key);
        }
        BlokbaySubsStore::uninstall();

        return parent::uninstall();
    }

    /**
     * Text in the language of the page, or in another language (emails), without HTML escaping.
     */
    public function t($string, $iso = null)
    {
        return BlokbaySubsBridge::text($this, $string, $iso);
    }

    public function keys()
    {
        return BlokbaySubsBridge::keys(self::PREFIX);
    }

    public function api()
    {
        $k = $this->keys();

        return new BlokbaySubsApi($k['secret'], $k['base']);
    }

    public function shopUid()
    {
        $uid = (string) Configuration::get('BLOKBAYSUBS_SHOP_UID');
        if (!preg_match('/^[0-9a-f]{16}$/', $uid)) {
            $uid = bin2hex(random_bytes(8));
            Configuration::updateValue('BLOKBAYSUBS_SHOP_UID', $uid);
        }

        return $uid;
    }

    public function renewalConfig()
    {
        return BlokbaySubsSchedule::config([
            'invoice_days' => Configuration::get('BLOKBAYSUBS_INVOICE_DAYS'),
            'reminder_days' => (string) Configuration::get('BLOKBAYSUBS_REMINDER_DAYS'),
            'grace_days' => Configuration::get('BLOKBAYSUBS_GRACE_DAYS'),
            'expire_days' => Configuration::get('BLOKBAYSUBS_EXPIRE_DAYS'),
        ]);
    }

    /* Checkout */

    /**
     * True when the cart holds a crypto subscription product.
     */
    public static function cartHasSubscription($cart)
    {
        if (!($cart instanceof Cart) || !$cart->id) {
            return false;
        }
        foreach ($cart->getProducts() as $p) {
            if (BlokbaySubsStore::productPlan((int) $p['id_product'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * "Pay with crypto" for carts with a crypto subscription (other carts keep the other payment methods of the shop).
     */
    public function hookPaymentOptions($params)
    {
        $cart = isset($params['cart']) ? $params['cart'] : null;
        if (!$this->active || $this->keys()['secret'] === '' || !self::cartHasSubscription($cart)) {
            return [];
        }
        $currency = new Currency((int) $cart->id_currency);
        if (!BlokbaySubsApi::supported($currency->iso_code)) {
            return [];
        }
        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($this->t('Pay with crypto'))
            ->setAdditionalInformation(htmlspecialchars(BlokbaySubsBridge::onlyMyCoins(self::PREFIX, $this->t('Pay in crypto (USDT, USDC, ETH, BTC or SOL). Renewals are paid with a link sent by email: nothing is charged automatically.')), ENT_QUOTES, 'UTF-8'))
            ->setAction($this->context->link->getModuleLink($this->name, 'pay', [], true));

        return [$option];
    }

    /**
     * A cart with a crypto subscription is paid with this module only, because every renewal is paid on Blokbay
     * (hook of PrestaShop 1.7.7 and later; on older versions the other methods stay visible).
     */
    public function hookActionPresentPaymentOptions($params)
    {
        if (!isset($params['paymentOptions']) || !is_array($params['paymentOptions']) || empty($params['paymentOptions'][$this->name])) {
            return;
        }
        if (self::cartHasSubscription($this->context->cart)) {
            $params['paymentOptions'] = [$this->name => $params['paymentOptions'][$this->name]];
        }
    }

    /**
     * Creates (or reuses while it is open) the Blokbay payment of an order and returns the address of the payment page.
     *
     * @return array ['url' => string] or ['error' => string]
     */
    public function paymentFor(Order $order, $cancelUrl)
    {
        $currency = new Currency((int) $order->id_currency);
        $iso = strtoupper((string) $currency->iso_code);
        if (!BlokbaySubsApi::supported($iso)) {
            return ['error' => 'currency'];
        }
        $customer = new Customer((int) $order->id_customer);
        $amount = BlokbaySubsApi::amount($order->total_paid_tax_incl, $iso);
        $success = $this->context->link->getPageLink('order-confirmation', true, (int) $order->id_lang, [
            'id_cart' => (int) $order->id_cart,
            'id_module' => (int) $this->id,
            'id_order' => (int) $order->id,
            'key' => $customer->secure_key,
        ]);
        $fields = [
            'amount' => $amount,
            'currency' => $iso,
            'reference' => (string) $order->reference,
            'description' => sprintf($this->t('Order %s', Language::getIsoById((int) $order->id_lang)), $order->reference),
            'customer_email' => (string) $customer->email,
            'url_success' => $success,
            'url_cancel' => (string) $cancelUrl,
        ];
        if (!Validate::isEmail($fields['customer_email'])) {
            unset($fields['customer_email']);
        }
        $api = $this->api();
        $key = 'pssub-' . BlokbaySubsApi::idempotencyKey($this->shopUid(), (int) $order->id, $order->reference, $amount, $iso);
        $res = $api->createPayment($fields, $key);
        if (!empty($res['id']) && (!BlokbaySubsApi::matchesOrder($res, $order->reference, $amount, $iso) || (isset($res['status']) && $res['status'] !== 'pending'))) {
            // A payment of another order, or one that is no longer open (expired): a new one.
            $res = $api->createPayment($fields, substr($key, 0, 80) . '-' . bin2hex(random_bytes(6)));
        }
        $url = BlokbaySubsBridge::paymentPageUrl(isset($res['url']) ? $res['url'] : '');
        if (empty($res['id']) || !BlokbaySubsBridge::validPaymentId($res['id']) || $url === '' || !BlokbaySubsApi::matchesOrder($res, $order->reference, $amount, $iso)) {
            PrestaShopLogger::addLog('Blokbay subscriptions: ' . (isset($res['error']) && is_string($res['error']) ? substr($res['error'], 0, 60) : 'error'), 3, null, 'Order', (int) $order->id);

            return ['error' => isset($res['error']) && is_string($res['error']) ? $res['error'] : 'error'];
        }
        BlokbaySubsStore::addPayment($res['id'], (int) $order->id, $amount, $iso);

        return ['url' => $url, 'id' => $res['id']];
    }

    /**
     * Back on the confirmation page: if the webhook is late, ask the API (server side, secret key).
     */
    public function hookDisplayPaymentReturn($params)
    {
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$this->active || !($order instanceof Order) || $order->module !== $this->name || $order->hasBeenPaid()) {
            return '';
        }
        $this->checkOrder($order);

        return '';
    }

    /**
     * Asks the API for the last payment of an order and applies it.
     */
    public function checkOrder(Order $order)
    {
        $id = BlokbaySubsStore::lastPaymentOf((int) $order->id);
        if (!BlokbaySubsBridge::validPaymentId($id)) {
            return 'no payment';
        }
        $payment = $this->api()->getPayment($id);

        return isset($payment['id']) && $payment['id'] === $id ? $this->applyPayment($payment) : 'not found';
    }

    /**
     * Applies a Blokbay payment of this module (webhook or check).
     * Paid: "Payment accepted" once, amount and currency checked. Expired: the first order is cancelled if still awaiting payment; a
     * renewal stays payable (the "Pay now" link creates a new payment page).
     */
    public function applyPayment(array $payment)
    {
        if (empty($payment['id']) || !is_string($payment['id'])) {
            return 'no payment';
        }
        $row = BlokbaySubsStore::payment($payment['id']);
        if (!$row) {
            return 'unknown payment';
        }
        $order = new Order((int) $row['id_order']);
        if (!Validate::isLoadedObject($order)) {
            return 'unknown order';
        }
        BlokbaySubsBridge::prepareContext($order);
        $status = isset($payment['status']) ? $payment['status'] : '';
        if ($status === 'paid') {
            $amount = isset($payment['amount']) ? (string) $payment['amount'] : '';
            $currency = isset($payment['currency']) ? (string) $payment['currency'] : '';
            if ($row['amount'] !== $amount || $row['currency'] !== $currency || (isset($payment['reference']) && (string) $payment['reference'] !== (string) $order->reference)) {
                $this->privateNote($order, $this->t('Blokbay: amount does not match the order, check it in the Blokbay dashboard.'));

                return 'amount mismatch';
            }
            if ($order->hasBeenPaid()) {
                return 'already paid';
            }
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->changeIdOrderState((int) Configuration::get('PS_OS_PAYMENT'), $order, true);
            $history->addWithemail();
            $order = new Order((int) $order->id);
            $payments = $order->getOrderPaymentCollection();
            $first = count($payments) ? $payments->getFirst() : false;
            if ($first instanceof OrderPayment && !empty($payment['tx']) && is_string($payment['tx'])) {
                $first->transaction_id = Tools::substr($payment['tx'], 0, 254);
                $first->update();
            }

            return 'paid';
        }
        if ($status === 'expired' && !BlokbaySubsStore::renewal((int) $order->id) && !$order->hasBeenPaid()
            && (int) $order->getCurrentState() === (int) Configuration::get('BLOKBAYSUBS_OS_AWAITING')) {
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->changeIdOrderState((int) Configuration::get('PS_OS_CANCELED'), $order);
            $history->add();

            return 'expired';
        }

        return 'ok';
    }

    /**
     * Private message on an order (seen only in the back office).
     */
    public function privateNote(Order $order, $text)
    {
        $msg = new Message();
        $msg->message = Tools::substr(strip_tags((string) $text), 0, 1600);
        $msg->id_order = (int) $order->id;
        $msg->id_cart = (int) $order->id_cart;
        $msg->id_customer = (int) $order->id_customer;
        $msg->private = true;

        return $msg->add();
    }

    /* Webhook */

    /**
     * Checks and applies a webhook event. $shared: request sent to the webhook address of another Blokbay module, whose answer is
     * the one Blokbay receives (null is returned for events that are not for this module).
     *
     * @return array|null [HTTP code, message]
     */
    public function handleWebhook($raw, $signature, $shared = false, $now = null)
    {
        $v = BlokbaySubsBridge::verify($raw, $signature, self::PREFIX, $now);
        if (!$v['ok']) {
            return $shared ? null : [400, $v['error']];
        }
        Configuration::updateValue(self::PREFIX . '_WEBHOOK_SEEN', (string) time());
        if ($v['event']['type'] === 'ping') {
            return $shared ? null : [200, 'pong'];
        }
        if (empty($v['payment']['id'])) {
            return $shared ? null : [200, 'ok'];
        }
        $res = $this->applyPayment($v['payment']);
        if ($shared && $res === 'unknown payment') {
            return null;
        }

        return [200, $res];
    }

    /**
     * Webhook sent to the address of another Blokbay module (normally the Blokbay payment module): payments of this module are
     * applied here, after that module has answered.
     */
    public function hookActionDispatcher($params)
    {
        $class = isset($params['controller_class']) ? (string) $params['controller_class'] : '';
        if (!$this->active || empty($params['is_module']) || !BlokbaySubsBridge::isBlokbayWebhook($class)
            || strcasecmp($class, 'BlokbaysubscriptionsWebhookModuleFrontController') === 0 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            return;
        }
        // Applied when that page has been built (PrestaShop needs its services to change orders and send emails).
        register_shutdown_function([$this, 'sharedWebhook'], BlokbaySubsBridge::rawBody(), BlokbaySubsBridge::signatureHeader());
    }

    /**
     * @internal called at the end of a request to the webhook address of another Blokbay module
     */
    public function sharedWebhook($raw, $signature)
    {
        try {
            $this->handleWebhook($raw, $signature, true);
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Blokbay subscriptions webhook: ' . $e->getMessage(), 3);
        }
    }

    /**
     * Hourly check run by the visits of the shop (at most once an hour, after the page has been built). A cron job on the cron
     * address of the module does the same at a fixed time.
     */
    public function hookActionDispatcherAfter($params)
    {
        if (!$this->active || (isset($params['controller_type']) && (int) $params['controller_type'] !== Dispatcher::FC_FRONT)) {
            return;
        }
        $last = (int) Configuration::getGlobalValue('BLOKBAYSUBS_LAST_RUN');
        if (time() - $last < self::RUN_EVERY) {
            return;
        }
        Configuration::updateGlobalValue('BLOKBAYSUBS_LAST_RUN', time());
        try {
            $this->runRenewals();
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Blokbay subscriptions: ' . $e->getMessage(), 3);
        }
    }

    /* Subscriptions */

    /**
     * Paid order (payment received, or marked paid by the shop): a renewal renews its subscription, a first order creates them.
     */
    public function hookActionOrderStatusPostUpdate($params)
    {
        $state = isset($params['newOrderStatus']) ? $params['newOrderStatus'] : null;
        $idOrder = isset($params['id_order']) ? (int) $params['id_order'] : 0;
        if (!$idOrder || !($state instanceof OrderState) || !$state->paid) {
            return;
        }
        $renewal = BlokbaySubsStore::renewal($idOrder);
        if ($renewal) {
            if (BlokbaySubsStore::claimRenewal($idOrder)) {
                $this->renewalPaid((int) $renewal['id_subscription'], new Order($idOrder));
            }

            return;
        }
        if (!BlokbaySubsStore::hasParent($idOrder)) {
            $this->createFromOrder(new Order($idOrder));
        }
    }

    /**
     * One subscription for each crypto subscription line of a paid order.
     *
     * @return int[] new subscription ids
     */
    public function createFromOrder(Order $order, $paidAt = null)
    {
        $ids = [];
        if (!Validate::isLoadedObject($order)) {
            return $ids;
        }
        // Two requests for the same paid order (webhook and status check) must not both create the subscriptions.
        if (!BlokbaySubsStore::claimOrder((int) $order->id) || BlokbaySubsStore::hasParent((int) $order->id)) {
            return $ids;
        }
        try {
            $paidAt = $paidAt === null ? time() : (int) $paidAt;
            $currency = new Currency((int) $order->id_currency);
            $customer = new Customer((int) $order->id_customer);
            $iso = Language::getIsoById((int) $order->id_lang);
            foreach ($order->getProducts() as $line) {
                $plan = BlokbaySubsStore::productPlan((int) $line['product_id']);
                if (!$plan) {
                    continue;
                }
                $start = BlokbaySubsSchedule::start($paidAt, $plan['period']);
                $id = BlokbaySubsStore::create([
                    'id_shop' => (int) $order->id_shop,
                    'id_customer' => (int) $order->id_customer,
                    'id_lang' => (int) $order->id_lang,
                    'email' => (string) $customer->email,
                    'id_product' => (int) $line['product_id'],
                    'id_product_attribute' => (int) $line['product_attribute_id'],
                    'name' => Tools::substr((string) $line['product_name'], 0, 250),
                    'qty' => max(1, (int) $line['product_quantity']),
                    'unit_price_te' => (string) (float) $line['unit_price_tax_excl'],
                    'amount' => BlokbaySubsApi::amount($line['total_price_tax_incl'], $currency->iso_code),
                    'id_currency' => (int) $order->id_currency,
                    'currency' => strtoupper((string) $currency->iso_code),
                    'period' => $plan['period'],
                    'length' => (int) $plan['length'],
                    'payments' => 1,
                    'anchor' => (int) $start['anchor'],
                    'next' => (int) $start['next'],
                    'status' => 'active',
                    'parent' => (int) $order->id,
                    'id_address_delivery' => (int) $order->id_address_delivery,
                    'id_address_invoice' => (int) $order->id_address_invoice,
                    'id_carrier' => (int) $order->id_carrier,
                    'started' => $paidAt,
                ]);
                if (!$id) {
                    continue;
                }
                $this->privateNote($order, sprintf($this->t('Crypto subscription #%1$d started. Next payment: %2$s.', $iso), $id, $this->dateText($start['next'], (int) $order->id_lang)));
                $ids[] = $id;
            }
        } finally {
            // Nothing created (no subscription line, or an error): the order can be claimed again by the next request.
            if (!$ids) {
                BlokbaySubsStore::releaseOrder((int) $order->id);
            }
        }

        return $ids;
    }

    /**
     * A renewal order was paid: one more period.
     */
    public function renewalPaid($idSub, Order $order, $paidAt = null)
    {
        $sub = BlokbaySubsStore::get($idSub);
        if (!$sub || !in_array($sub['status'], ['active', 'suspended', 'expired'], true)) {
            return false;
        }
        $paidAt = $paidAt === null ? time() : (int) $paidAt;
        if ($sub['status'] === 'expired') {
            $sub['status'] = 'suspended'; // Paid late after the expiry: a new period from the payment.
        }
        $dates = BlokbaySubsSchedule::afterPayment($sub, $paidAt);
        BlokbaySubsStore::update($idSub, $dates + ['status' => 'active', 'renewal' => 0, 'reminders' => [], 'suspended' => 0]);
        $this->privateNote($order, sprintf($this->t('Crypto subscription #%1$d renewed. Next payment: %2$s.', Language::getIsoById((int) $order->id_lang)), $idSub, $this->dateText($dates['next'], (int) $order->id_lang)));

        return true;
    }

    /**
     * Hourly check of the live subscriptions (and of the open payments, in case a webhook was missed).
     *
     * @return array number of actions by type
     */
    public function runRenewals($now = null, $limit = self::RUN_LIMIT)
    {
        $now = $now === null ? time() : (int) $now;
        $cfg = $this->renewalConfig();
        $done = ['checked' => 0];
        $checks = 0;
        foreach (BlokbaySubsStore::liveIds(500) as $id) {
            if ($done['checked'] >= $limit) {
                break;
            }
            $sub = BlokbaySubsStore::get($id);
            if (!$sub) {
                continue;
            }
            if ($sub['renewal'] && $checks < 20) {
                $open = new Order($sub['renewal']);
                if (Validate::isLoadedObject($open) && !$open->hasBeenPaid() && BlokbaySubsStore::lastPaymentOf($open->id) !== '') {
                    ++$checks;
                    $this->checkOrder($open);
                    $sub = BlokbaySubsStore::get($id);
                }
            }
            $decision = BlokbaySubsSchedule::decide($sub, $now, $cfg);
            if ($decision['action'] !== 'none') {
                $this->apply($sub, $decision, $now, $cfg);
                $done[$decision['action']] = (isset($done[$decision['action']]) ? $done[$decision['action']] : 0) + 1;
                ++$done['checked'];
            }
        }

        return $done;
    }

    /**
     * Applies one decision of the calendar.
     */
    public function apply(array $sub, array $decision, $now, array $cfg)
    {
        $id = $sub['id'];
        switch ($decision['action']) {
            case 'invoice':
                $order = $this->createRenewalOrder($sub);
                if ($order) {
                    $this->sendEmail('invoice', BlokbaySubsStore::get($id), $order, $cfg);
                }
                break;
            case 'remind':
                BlokbaySubsStore::update($id, ['reminders' => array_merge($sub['reminders'], $decision['mark'])]);
                $order = new Order($sub['renewal']);
                if (Validate::isLoadedObject($order) && !$order->hasBeenPaid()) {
                    $this->sendEmail('reminder', $sub, $order, $cfg);
                    $this->privateNote($order, $this->t('Payment reminder sent to the customer.', Language::getIsoById((int) $order->id_lang)));
                }
                break;
            case 'suspend':
                BlokbaySubsStore::update($id, ['status' => 'suspended', 'suspended' => (int) $now]);
                $sub['status'] = 'suspended';
                $sub['suspended'] = (int) $now;
                $order = new Order($sub['renewal']);
                $this->sendEmail('suspended', $sub, Validate::isLoadedObject($order) && !$order->hasBeenPaid() ? $order : null, $cfg);
                break;
            case 'expire':
                $this->close($sub, 'expired', $now);
                $this->sendEmail('expired', $sub, null, $cfg);
                break;
            case 'end':
                $this->close($sub, 'ended', $now);
                break;
            case 'cancel':
                $this->close($sub, 'cancelled', $now);
                break;
        }
    }

    /**
     * Final status, with the open renewal order cancelled.
     */
    public function close(array $sub, $status, $now)
    {
        if ($sub['renewal']) {
            $this->cancelOrder($sub['renewal']);
        }
        BlokbaySubsStore::update($sub['id'], ['status' => $status, 'renewal' => 0, 'ended' => (int) $now]);
    }

    private function cancelOrder($idOrder)
    {
        $order = new Order((int) $idOrder);
        if (!Validate::isLoadedObject($order) || $order->hasBeenPaid() || (int) $order->getCurrentState() === (int) Configuration::get('PS_OS_CANCELED')) {
            return;
        }
        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState((int) Configuration::get('PS_OS_CANCELED'), $order);
        $history->add();
        $this->privateNote($order, $this->t('Crypto subscription cancelled: renewal no longer due.', Language::getIsoById((int) $order->id_lang)));
    }

    /**
     * Customer (or shop) cancels.
     *
     * @return string new status, empty when nothing changed
     */
    public function cancelSubscription($idSub, $now = null)
    {
        $sub = BlokbaySubsStore::get($idSub);
        $now = $now === null ? time() : (int) $now;
        if (!$sub) {
            return '';
        }
        $status = BlokbaySubsSchedule::statusAfterCancel($sub, $now);
        if ($status === 'cancelled') {
            $this->close($sub, 'cancelled', $now);
        } elseif ($status === 'pending-cancel') {
            if ($sub['renewal']) {
                $this->cancelOrder($sub['renewal']);
            }
            BlokbaySubsStore::update($idSub, ['status' => 'pending-cancel', 'renewal' => 0]);
        }

        return $status;
    }

    /**
     * Renewal order of the next period: same product, quantity and unit price as at sign-up (taxes and shipping computed again).
     * The open renewal order is returned when there is one.
     *
     * @return Order|null
     */
    public function createRenewalOrder(array $sub)
    {
        if ($sub['renewal']) {
            $open = new Order($sub['renewal']);
            if (Validate::isLoadedObject($open) && !$open->hasBeenPaid() && (int) $open->getCurrentState() !== (int) Configuration::get('PS_OS_CANCELED')) {
                return $open;
            }
        }
        $customer = new Customer($sub['id_customer']);
        $currency = new Currency($sub['id_currency']);
        if (!Validate::isLoadedObject($customer) || !Validate::isLoadedObject($currency)) {
            return null;
        }
        $saved = [];
        foreach (['cart', 'customer', 'currency', 'language', 'country', 'shop'] as $k) {
            $saved[$k] = isset($this->context->$k) ? $this->context->$k : null;
        }
        $specific = null;
        $order = null;
        try {
            $lang = $sub['id_lang'] ?: (int) Configuration::get('PS_LANG_DEFAULT');
            $cart = new Cart();
            $cart->id_customer = (int) $customer->id;
            $cart->id_currency = (int) $currency->id;
            $cart->id_lang = (int) $lang;
            $cart->id_shop = (int) $sub['id_shop'];
            $cart->id_shop_group = (int) Shop::getGroupFromShop((int) $sub['id_shop']);
            $cart->id_address_delivery = $this->liveAddress($sub['id_address_delivery'], $customer);
            $cart->id_address_invoice = $this->liveAddress($sub['id_address_invoice'], $customer) ?: $cart->id_address_delivery;
            $cart->secure_key = $customer->secure_key;
            $cart->id_carrier = (int) $sub['id_carrier'];
            if (!$cart->add()) {
                return null;
            }
            $this->context->cart = $cart;
            $this->context->customer = $customer;
            $this->context->currency = $currency;
            if ((float) $sub['unit_price_te'] > 0) {
                $specific = new SpecificPrice();
                $specific->id_shop = 0;
                $specific->id_shop_group = 0;
                $specific->id_cart = (int) $cart->id;
                $specific->id_product = (int) $sub['id_product'];
                $specific->id_product_attribute = (int) $sub['id_product_attribute'];
                $specific->id_currency = (int) $currency->id;
                $specific->id_country = 0;
                $specific->id_group = 0;
                $specific->id_customer = (int) $customer->id;
                $specific->price = (float) $sub['unit_price_te'];
                $specific->from_quantity = 1;
                $specific->reduction = 0;
                $specific->reduction_type = 'amount';
                $specific->reduction_tax = 1;
                $specific->from = '0000-00-00 00:00:00';
                $specific->to = '0000-00-00 00:00:00';
                if (!$specific->add()) {
                    $specific = null;
                }
            }
            $cart->updateQty((int) $sub['qty'], (int) $sub['id_product'], (int) $sub['id_product_attribute'] ?: null, false, 'up', 0, null, false, true);
            if (!$cart->getProducts(true)) {
                $cart->delete();

                return null;
            }
            if ($cart->id_carrier && $cart->id_address_delivery && !$cart->isVirtualCart()) {
                $cart->setDeliveryOption([(int) $cart->id_address_delivery => (int) $cart->id_carrier . ',']);
                $cart->update();
            }
            $state = BlokbaySubsBridge::awaitingState($this, 'BLOKBAYSUBS_OS_AWAITING');
            $this->validateOrder(
                (int) $cart->id,
                $state,
                (float) $cart->getOrderTotal(true, Cart::BOTH),
                $this->displayName,
                null,
                [],
                (int) $currency->id,
                false,
                $customer->secure_key
            );
            $order = new Order((int) $this->currentOrder);
        } catch (Exception $e) {
            PrestaShopLogger::addLog('Blokbay subscriptions: renewal order of #' . (int) $sub['id'] . ' not created: ' . $e->getMessage(), 3);
            $order = null;
        } finally {
            if ($specific && $specific->id) {
                $specific->delete();
            }
            foreach ($saved as $k => $v) {
                $this->context->$k = $v;
            }
        }
        if (!$order || !Validate::isLoadedObject($order)) {
            return null;
        }
        BlokbaySubsStore::addRenewal((int) $order->id, $sub['id'], $sub['next']);
        BlokbaySubsStore::update($sub['id'], ['renewal' => (int) $order->id, 'reminders' => []]);
        $this->privateNote($order, sprintf($this->t('Renewal order of crypto subscription #%d. Payment link sent to the customer.', Language::getIsoById((int) $order->id_lang)), $sub['id']));

        return $order;
    }

    /**
     * Address of the subscription when it still exists, otherwise the first address of the customer (0 for virtual products).
     */
    private function liveAddress($idAddress, Customer $customer)
    {
        $a = new Address((int) $idAddress);
        if (Validate::isLoadedObject($a) && !$a->deleted && (int) $a->id_customer === (int) $customer->id) {
            return (int) $a->id;
        }
        $id = (int) Address::getFirstCustomerAddressId((int) $customer->id);

        return $id ?: 0;
    }

    /**
     * Secret token of the "Pay now" link of an order.
     */
    public function payToken(Order $order)
    {
        return substr(hash_hmac('sha256', 'blokbaysubs-pay|' . (int) $order->id . '|' . $order->secure_key, _COOKIE_KEY_), 0, 32);
    }

    /**
     * Stable "Pay now" address of an order: it does not expire, every visit leads to an open Blokbay payment page.
     */
    public function payUrl(Order $order)
    {
        return $this->context->link->getModuleLink($this->name, 'renew', ['id_order' => (int) $order->id, 'token' => $this->payToken($order)], true, (int) $order->id_lang);
    }

    public function dateText($ts, $idLang = 0)
    {
        $lang = $idLang ? new Language((int) $idLang) : null;
        $format = $lang && Validate::isLoadedObject($lang) && $lang->date_format_lite ? $lang->date_format_lite : 'Y-m-d';

        return date($format, (int) $ts);
    }

    /**
     * One of the customer emails, in the language of the customer.
     *
     * @param string $type invoice, reminder, suspended or expired
     */
    public function sendEmail($type, array $sub, $order, array $cfg)
    {
        $to = $sub['email'];
        if (!Validate::isEmail($to)) {
            return false;
        }
        $idLang = $sub['id_lang'] ?: (int) Configuration::get('PS_LANG_DEFAULT');
        $iso = Language::getIsoById($idLang);
        $name = $sub['name'];
        $amount = $order ? BlokbaySubsBridge::money($order->total_paid_tax_incl, $sub['currency']) : '';
        $due = $this->dateText($sub['next'], $idLang);
        switch ($type) {
            case 'invoice':
                $subject = sprintf($this->t('Renewal of your subscription: %s', $iso), $name);
                $heading = $this->t('Your subscription renews soon', $iso);
                $text = sprintf($this->t('Your subscription to %1$s renews on %2$s. Amount: %3$s. Pay with the button below in USDT, USDC or another coin, from your wallet or an exchange. Nothing is charged automatically.', $iso), $name, $due, $amount);
                break;
            case 'reminder':
                $subject = sprintf($this->t('Reminder: renewal of %s to pay', $iso), $name);
                $heading = $this->t('Your renewal is waiting for payment', $iso);
                $text = sprintf($this->t('The renewal of %1$s was due on %2$s and has not been paid yet. Amount: %3$s. Pay by %4$s to keep your subscription active.', $iso), $name, $due, $amount, $this->dateText(BlokbaySubsSchedule::payBy($sub, $cfg), $idLang));
                break;
            case 'suspended':
                $subject = sprintf($this->t('Your subscription is suspended: %s', $iso), $name);
                $heading = $this->t('Subscription suspended', $iso);
                $text = sprintf($this->t('We have not received the renewal payment, so your subscription to %1$s is suspended. Pay now to reactivate it at once. Without payment it expires on %2$s.', $iso), $name, $this->dateText(BlokbaySubsSchedule::expiresAt($sub, $cfg), $idLang));
                break;
            default:
                $subject = sprintf($this->t('Your subscription has expired: %s', $iso), $name);
                $heading = $this->t('Subscription expired', $iso);
                $text = sprintf($this->t('Your subscription to %s has expired because the renewal was not paid. You can subscribe again from the store at any time.', $iso), $name);
        }
        $account = $this->context->link->getModuleLink($this->name, 'account', [], true, $idLang);
        $payUrl = $order ? $this->payUrl($order) : '';
        $h = function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        };
        $vars = [
            '{heading}' => $h($heading),
            '{message}' => $h($text),
            '{pay_button}' => $payUrl !== '' ? '<p style="margin:24px 0"><a href="' . $h($payUrl) . '" style="display:inline-block;padding:12px 24px;background:#111111;color:#ffffff;text-decoration:none;border-radius:4px">' . $h($this->t('Pay now', $iso)) . '</a></p>' : '',
            '{pay_text}' => $payUrl !== '' ? $this->t('Pay now', $iso) . ': ' . $payUrl : '',
            '{account_text}' => $h($this->t('You can see and cancel your subscriptions in your account:', $iso)),
            '{account_url}' => $h($account),
            '{shop_name}' => $h(Configuration::get('PS_SHOP_NAME')),
        ];
        self::$sentMails[] = ['type' => $type, 'to' => $to, 'subject' => $subject, 'text' => $text, 'pay_url' => $payUrl, 'iso' => $iso];

        return (bool) Mail::Send($idLang, 'blokbaysubs', $subject, $vars, $to, null, null, null, null, null, __DIR__ . '/mails/', false, (int) $sub['id_shop']);
    }

    /* Front office */

    public function hookDisplayCustomerAccount()
    {
        if (!$this->active) {
            return '';
        }
        $this->context->smarty->assign([
            'blokbaysubs_url' => $this->context->link->getModuleLink($this->name, 'account', [], true),
            'blokbaysubs_title' => $this->t('Crypto subscriptions'),
        ]);

        return $this->display(__FILE__, 'views/templates/hook/account-link.tpl');
    }

    /**
     * Billing period on the product page of a subscription product.
     */
    public function hookDisplayProductAdditionalInfo($params)
    {
        $id = 0;
        if (isset($params['product'])) {
            $p = $params['product'];
            $id = is_array($p) || $p instanceof ArrayAccess ? (int) (isset($p['id_product']) ? $p['id_product'] : 0) : (int) (isset($p->id) ? $p->id : 0);
        }
        $plan = $id ? BlokbaySubsStore::productPlan($id) : null;
        if (!$this->active || !$plan) {
            return '';
        }
        $this->context->smarty->assign([
            'blokbaysubs_title' => $this->t('Crypto subscription'),
            'blokbaysubs_period' => $this->periodText($plan['period']),
            'blokbaysubs_length' => $plan['length'] > 0 ? sprintf($this->t('Number of payments: %d'), $plan['length']) : $this->t('Until cancelled'),
            'blokbaysubs_note' => $this->t('The regular price is paid at sign-up and then once per period, with a crypto payment link sent by email.'),
        ]);

        return $this->display(__FILE__, 'views/templates/hook/product.tpl');
    }

    public function periodText($period, $iso = null)
    {
        $map = ['week' => 'every week', 'month' => 'every month', 'year' => 'every year'];

        return $this->t($map[BlokbaySubsSchedule::period($period)], $iso);
    }

    public function statusText($status)
    {
        $map = ['pending' => 'Pending', 'active' => 'Active', 'suspended' => 'Suspended', 'pending-cancel' => 'Pending cancellation', 'cancelled' => 'Cancelled', 'expired' => 'Expired', 'ended' => 'Ended'];

        return isset($map[$status]) ? $this->t($map[$status]) : $status;
    }

    /* Back office */

    /**
     * Saves the settings form. Empty key fields keep the saved value (the public key can be cleared).
     *
     * @return string[] errors
     */
    public function saveSettings(array $in)
    {
        foreach (['BLOKBAYSUBS_SECRET_KEY', 'BLOKBAYSUBS_PUBLIC_KEY', 'BLOKBAYSUBS_WEBHOOK_SECRET'] as $key) {
            $value = BlokbaySubsBridge::cleanKey(isset($in[$key]) ? $in[$key] : '');
            if ($value !== '' || $key === 'BLOKBAYSUBS_PUBLIC_KEY') {
                Configuration::updateValue($key, $value);
            }
        }
        if (isset($in['BLOKBAYSUBS_CLEAR_KEYS']) && $in['BLOKBAYSUBS_CLEAR_KEYS']) {
            foreach (['BLOKBAYSUBS_SECRET_KEY', 'BLOKBAYSUBS_PUBLIC_KEY', 'BLOKBAYSUBS_WEBHOOK_SECRET'] as $key) {
                Configuration::updateValue($key, '');
            }
        }
        if (isset($in['BLOKBAYSUBS_BASE_URL'])) {
            Configuration::updateValue('BLOKBAYSUBS_BASE_URL', BlokbaySubsBridge::cleanBaseUrl($in['BLOKBAYSUBS_BASE_URL']));
        }
        foreach (['BLOKBAYSUBS_INVOICE_DAYS', 'BLOKBAYSUBS_GRACE_DAYS', 'BLOKBAYSUBS_EXPIRE_DAYS'] as $key) {
            if (isset($in[$key]) && is_numeric($in[$key])) {
                Configuration::updateValue($key, max(0, min(365, (int) $in[$key])));
            }
        }
        if (isset($in['BLOKBAYSUBS_REMINDER_DAYS'])) {
            Configuration::updateValue('BLOKBAYSUBS_REMINDER_DAYS', implode(', ', BlokbaySubsSchedule::daysList((string) $in['BLOKBAYSUBS_REMINDER_DAYS'], 366)));
        }

        return [];
    }

    /**
     * Adds or changes a subscription product.
     *
     * @return string error, empty when saved
     */
    public function saveProductPlan($idProduct, $period, $length)
    {
        $product = new Product((int) $idProduct);
        if (!(int) $idProduct || !Validate::isLoadedObject($product)) {
            return $this->t('Product not found.');
        }
        if (!in_array($period, BlokbaySubsSchedule::PERIODS, true)) {
            return $this->t('Choose the billing period.');
        }
        $length = trim((string) $length);
        if ($length !== '' && (!ctype_digit($length) || (int) $length > 1000)) {
            return $this->t('The number of payments must be a whole number (empty = until cancelled).');
        }
        BlokbaySubsStore::saveProduct((int) $idProduct, $period, (int) $length);

        return '';
    }

    public function getContent()
    {
        BlokbaySubsBridge::connectActions($this, self::PREFIX, 'prestashop-subscriptions');
        $out = '';
        $adminUrl = AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . Tools::getAdminTokenLite('AdminModules');
        if (Tools::isSubmit('submitBlokbaysubs')) {
            $this->saveSettings($_POST);
            $out .= $this->displayConfirmation($this->t('Settings saved.'));
        } elseif (Tools::isSubmit('submitBlokbaysubsProduct')) {
            $err = $this->saveProductPlan((int) Tools::getValue('id_product'), (string) Tools::getValue('period'), (string) Tools::getValue('length'));
            $out .= $err !== '' ? $this->displayError($err) : $this->displayConfirmation($this->t('Settings saved.'));
        } elseif (Tools::isSubmit('deleteBlokbaysubsProduct')) {
            BlokbaySubsStore::deleteProduct((int) Tools::getValue('id_product'));
            $out .= $this->displayConfirmation($this->t('Settings saved.'));
        } elseif (Tools::isSubmit('blokbaysubsSendLink')) {
            $sub = BlokbaySubsStore::get((int) Tools::getValue('id_subscription'));
            if ($sub && in_array($sub['status'], ['active', 'suspended'], true)) {
                $order = $this->createRenewalOrder($sub);
                if ($order && $this->sendEmail($sub['status'] === 'suspended' ? 'suspended' : 'invoice', BlokbaySubsStore::get($sub['id']), $order, $this->renewalConfig())) {
                    $out .= $this->displayConfirmation($this->t('Payment link sent to the customer.'));
                } else {
                    $out .= $this->displayError($this->t('The crypto payment could not be created. Please try again in a few minutes.'));
                }
            }
        } elseif (Tools::isSubmit('blokbaysubsCancel')) {
            $status = $this->cancelSubscription((int) Tools::getValue('id_subscription'));
            $out .= $status !== '' ? $this->displayConfirmation($this->t('Subscription cancelled.')) : $this->displayError($this->t('This subscription cannot be changed.'));
        }
        $default = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
        if (Validate::isLoadedObject($default) && !BlokbaySubsApi::supported($default->iso_code)) {
            $out .= $this->displayWarning(sprintf($this->t('Blokbay accepts prices in %2$s. This store works in %1$s, so the crypto payment method stays hidden at checkout.'), $default->iso_code, implode(', ', array_keys(BlokbaySubsApi::CURRENCIES))));
        }
        $out .= BlokbaySubsBridge::connectHtml($this, self::PREFIX);
        $webhook = $this->context->link->getModuleLink($this->name, 'webhook', [], true);
        $gatewayWebhook = Module::isInstalled('blokbay') ? $this->context->link->getModuleLink('blokbay', 'webhook', [], true) : '';
        $form = ['form' => [
            'legend' => ['title' => $this->t('Settings')],
            'description' => $gatewayWebhook !== ''
                ? sprintf($this->t('One webhook URL per Blokbay account: keep the URL of the Blokbay crypto payments module (%s). Payments of this module are read from it too.'), $gatewayWebhook)
                : sprintf($this->t('In Blokbay (Payments on your site) set the webhook URL to: %s'), $webhook),
            'input' => [
                ['type' => 'text', 'label' => $this->t('Send the payment link'), 'name' => 'BLOKBAYSUBS_INVOICE_DAYS', 'class' => 'fixed-width-sm', 'desc' => $this->t('Days before the due date.')],
                ['type' => 'text', 'label' => $this->t('Reminders'), 'name' => 'BLOKBAYSUBS_REMINDER_DAYS', 'class' => 'fixed-width-md', 'desc' => $this->t('Days after the due date, separated by commas (0 = on the due date). Leave empty for no reminders.')],
                ['type' => 'text', 'label' => $this->t('Grace period'), 'name' => 'BLOKBAYSUBS_GRACE_DAYS', 'class' => 'fixed-width-sm', 'desc' => $this->t('Days after the due date during which an unpaid subscription stays active. Then it is suspended.')],
                ['type' => 'text', 'label' => $this->t('Expiry'), 'name' => 'BLOKBAYSUBS_EXPIRE_DAYS', 'class' => 'fixed-width-sm', 'desc' => $this->t('Days after the suspension: if the renewal is still unpaid, the subscription expires and the renewal order is cancelled.')],
            ],
            'submit' => ['title' => $this->t('Save')],
        ]];
        list($advancedTitle, $advancedNote) = BlokbaySubsBridge::connectCore(self::PREFIX)->advanced();
        $formKeys = ['form' => [
            'legend' => ['title' => $advancedTitle],
            'description' => $advancedNote,
            'input' => [
                ['type' => 'text', 'label' => $this->t('Secret key'), 'name' => 'BLOKBAYSUBS_SECRET_KEY', 'desc' => $this->t('Leave the three keys empty to use the keys already saved in the Blokbay crypto payments module.')],
                ['type' => 'text', 'label' => $this->t('Public key'), 'name' => 'BLOKBAYSUBS_PUBLIC_KEY'],
                ['type' => 'text', 'label' => $this->t('Webhook signing secret'), 'name' => 'BLOKBAYSUBS_WEBHOOK_SECRET', 'desc' => $this->t('Saved. Leave empty to keep it.')],
                ['type' => 'text', 'label' => $this->t('API address'), 'name' => 'BLOKBAYSUBS_BASE_URL', 'desc' => $this->t('Leave as it is.')],
            ],
            'submit' => ['title' => $this->t('Save')],
        ]];
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->submit_action = 'submitBlokbaysubs';
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->fields_value = [
            'BLOKBAYSUBS_SECRET_KEY' => '',
            'BLOKBAYSUBS_WEBHOOK_SECRET' => '',
            'BLOKBAYSUBS_PUBLIC_KEY' => (string) Configuration::get('BLOKBAYSUBS_PUBLIC_KEY'),
            'BLOKBAYSUBS_BASE_URL' => BlokbaySubsBridge::cleanBaseUrl((string) Configuration::get('BLOKBAYSUBS_BASE_URL')),
            'BLOKBAYSUBS_INVOICE_DAYS' => (string) Configuration::get('BLOKBAYSUBS_INVOICE_DAYS'),
            'BLOKBAYSUBS_REMINDER_DAYS' => (string) Configuration::get('BLOKBAYSUBS_REMINDER_DAYS'),
            'BLOKBAYSUBS_GRACE_DAYS' => (string) Configuration::get('BLOKBAYSUBS_GRACE_DAYS'),
            'BLOKBAYSUBS_EXPIRE_DAYS' => (string) Configuration::get('BLOKBAYSUBS_EXPIRE_DAYS'),
        ];
        $products = [];
        foreach (BlokbaySubsStore::products() as $row) {
            $products[] = [
                'id_product' => (int) $row['id_product'],
                'name' => Product::getProductName((int) $row['id_product']),
                'period' => $this->periodText($row['period']),
                'length' => (int) $row['length'] > 0 ? (string) (int) $row['length'] : $this->t('Until cancelled'),
            ];
        }
        $subs = [];
        foreach (BlokbaySubsStore::latest(200) as $s) {
            $subs[] = [
                'id' => $s['id'],
                'email' => $s['email'],
                'name' => $s['name'],
                'amount' => BlokbaySubsBridge::money($s['amount'], $s['currency']) . ' ' . $this->periodText($s['period']),
                'status' => $this->statusText($s['status']),
                'next' => in_array($s['status'], ['active', 'suspended', 'pending-cancel'], true) ? $this->dateText($s['next'], (int) $this->context->language->id) : '',
                'payments' => $s['length'] > 0 ? sprintf($this->t('Payments: %1$d of %2$d'), $s['payments'], $s['length']) : (string) $s['payments'],
                'renewal' => $s['renewal'],
                'can_send' => in_array($s['status'], ['active', 'suspended'], true),
                'can_cancel' => in_array($s['status'], ['active', 'suspended'], true),
            ];
        }
        $this->context->smarty->assign([
            'bbs' => [
                'url' => $adminUrl,
                'products' => $products,
                'subs' => $subs,
                'cron' => $this->context->link->getModuleLink($this->name, 'cron', ['token' => (string) Configuration::get('BLOKBAYSUBS_CRON_TOKEN')], true),
                'periods' => ['week' => $this->t('Every week'), 'month' => $this->t('Every month'), 'year' => $this->t('Every year')],
                't' => [
                    'products' => $this->t('Subscription products'),
                    'product_id' => $this->t('Product ID'),
                    'product' => $this->t('Product'),
                    'period' => $this->t('Billing period'),
                    'length' => $this->t('Number of payments'),
                    'length_help' => $this->t('Optional. Total number of payments, the first one included. Leave empty for a subscription that runs until it is cancelled.'),
                    'add' => $this->t('Save'),
                    'remove' => $this->t('Remove'),
                    'none' => $this->t('No crypto subscriptions yet.'),
                    'list' => $this->t('Crypto subscriptions'),
                    'customer' => $this->t('Customer'),
                    'subscription' => $this->t('Subscription'),
                    'amount' => $this->t('Amount'),
                    'status' => $this->t('Status'),
                    'next' => $this->t('Next payment'),
                    'renewal' => $this->t('Renewal'),
                    'actions' => $this->t('Actions'),
                    'send' => $this->t('Send payment link now'),
                    'cancel' => $this->t('Cancel'),
                    'cancel_q' => $this->t('Cancel this subscription?'),
                    'cron' => $this->t('Cron job (optional)'),
                    'cron_help' => $this->t('Renewals are checked once an hour during the visits of the shop. For exact times, call this address every hour with a cron job:'),
                ],
            ],
        ]);

        return $out . $helper->generateForm([$form, $formKeys]) . $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }
}
