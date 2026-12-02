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
 * Cron address (secret token): renewal orders, payment links, reminders, suspensions and expiries.
 */
class BlokbaysubscriptionsCronModuleFrontController extends ModuleFrontController
{
    /** @var Blokbaysubscriptions */
    public $module;

    public function postProcess()
    {
        $token = (string) Tools::getValue('token');
        $saved = (string) Configuration::get('BLOKBAYSUBS_CRON_TOKEN');
        header('Content-Type: application/json; charset=utf-8');
        if ($saved === '' || $token === '' || !hash_equals($saved, $token)) {
            http_response_code(403);
            $this->ajaxRender(json_encode(['error' => 'token']));
            exit;
        }
        Configuration::updateGlobalValue('BLOKBAYSUBS_LAST_RUN', time());
        $this->ajaxRender(json_encode($this->module->runRenewals(null, 500)));
        exit;
    }
}
