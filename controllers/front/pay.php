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

/**
 * Checkout: creates the order "Awaiting crypto payment", then the Blokbay payment, and redirects to the Blokbay payment page.
 */
class BlokbaysubscriptionsPayModuleFrontController extends ModuleFrontController
{
    /** @var Blokbaysubscriptions */
    public $module;

    public function postProcess()
    {
        $cart = $this->context->cart;
        if (!$cart->id || !$cart->id_customer || !$cart->id_address_delivery || !$this->module->active || $this->module->keys()['secret'] === '') {
            Tools::redirect('index.php?controller=order&step=1');
        }
        $customer = new Customer((int) $cart->id_customer);
        $currency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($customer) || !BlokbaySubsApi::supported($currency->iso_code)) {
            Tools::redirect('index.php?controller=order&step=1');
        }
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $this->module->validateOrder(
            (int) $cart->id,
            BlokbaySubsBridge::awaitingState($this->module, 'BLOKBAYSUBS_OS_AWAITING'),
            $total,
            $this->module->displayName,
            null,
            [],
            (int) $currency->id,
            false,
            $customer->secure_key
        );
        $order = new Order((int) $this->module->currentOrder);
        $res = $this->module->paymentFor($order, $this->context->link->getPageLink('order', true));
        if (empty($res['url'])) {
            $this->paymentFailed($order, $cart);

            return;
        }
        Tools::redirect($res['url']);
    }

    /**
     * The order was created before the payment: "Payment error" and the cart back to the customer.
     */
    private function paymentFailed(Order $order, Cart $cart)
    {
        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState((int) Configuration::get('PS_OS_ERROR'), $order);
        $history->add();
        $copy = $cart->duplicate();
        if (is_array($copy) && !empty($copy['success']) && isset($copy['cart']) && Validate::isLoadedObject($copy['cart'])) {
            $this->context->cookie->__set('id_cart', (int) $copy['cart']->id);
            $this->context->cart = $copy['cart'];
            $this->context->cookie->write();
        }
        $this->errors[] = $this->module->t('The crypto payment could not be created. Please try again or choose another method.');
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
