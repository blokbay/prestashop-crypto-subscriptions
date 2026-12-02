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
 * "Pay now" link of the emails and of the account page: checks the secret token of the order, then sends the customer to an open
 * Blokbay payment page of that order (the same one while it is open, a new one when it expired). No login needed.
 */
class BlokbaysubscriptionsRenewModuleFrontController extends ModuleFrontController
{
    /** @var Blokbaysubscriptions */
    public $module;

    public function postProcess()
    {
        $order = new Order((int) Tools::getValue('id_order'));
        $token = (string) Tools::getValue('token');
        $account = $this->context->link->getModuleLink($this->module->name, 'account', [], true);
        if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name || $token === '' || !hash_equals($this->module->payToken($order), $token)) {
            $this->fail($this->module->t('This payment link is not valid.'), 404);

            return;
        }
        if ($order->hasBeenPaid()) {
            Tools::redirect($account);
        }
        $canceled = in_array((int) $order->getCurrentState(), [(int) Configuration::get('PS_OS_CANCELED'), (int) Configuration::get('PS_OS_ERROR')], true);
        if ($canceled) {
            $this->fail($this->module->t('This payment link is not valid.'), 410);

            return;
        }
        $res = $this->module->paymentFor($order, $account);
        if (empty($res['url'])) {
            $this->fail($this->module->t('The crypto payment could not be created. Please try again in a few minutes.'), 503);

            return;
        }
        Tools::redirect($res['url']);
    }

    private function fail($message, $code)
    {
        http_response_code($code);
        $this->errors[] = $message;
        $this->context->smarty->assign(['blokbaysubs_message' => $message]);
        $this->setTemplate('module:blokbaysubscriptions/views/templates/front/message.tpl');
    }
}
