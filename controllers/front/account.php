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
 * "Crypto subscriptions" page of the customer account: status, next payment, "Pay now" and "Cancel".
 */
class BlokbaysubscriptionsAccountModuleFrontController extends ModuleFrontController
{
    /** @var Blokbaysubscriptions */
    public $module;

    public $auth = true;
    public $authRedirection = 'my-account';

    public function postProcess()
    {
        if (!Tools::isSubmit('blokbaysubs_cancel')) {
            return;
        }
        $sub = BlokbaySubsStore::get((int) Tools::getValue('id_subscription'));
        if (!Tools::getValue('token') || Tools::getValue('token') !== Tools::getToken(false) || !$sub || (int) $sub['id_customer'] !== (int) $this->context->customer->id) {
            $this->errors[] = $this->module->t('This subscription cannot be changed.');

            return;
        }
        $status = $this->module->cancelSubscription($sub['id']);
        if ($status === 'pending-cancel') {
            $this->success[] = sprintf($this->module->t('Subscription cancelled. It stays active until %s.'), $this->module->dateText($sub['next'], (int) $this->context->language->id));
        } elseif ($status === 'cancelled') {
            $this->success[] = $this->module->t('Subscription cancelled.');
        } else {
            $this->errors[] = $this->module->t('This subscription cannot be changed.');
        }
        $this->redirectWithNotifications($this->context->link->getModuleLink($this->module->name, 'account', [], true));
    }

    public function initContent()
    {
        parent::initContent();
        $m = $this->module;
        $rows = [];
        foreach (BlokbaySubsStore::forCustomer((int) $this->context->customer->id) as $s) {
            $open = $s['renewal'] ? new Order($s['renewal']) : null;
            $payable = $open && Validate::isLoadedObject($open) && !$open->hasBeenPaid() && in_array($s['status'], ['active', 'suspended'], true);
            $next = '';
            if ($s['status'] === 'pending-cancel') {
                $next = sprintf($m->t('Active until %s'), $m->dateText($s['next'], (int) $this->context->language->id));
            } elseif (in_array($s['status'], ['active', 'suspended'], true)) {
                $next = $m->dateText($s['next'], (int) $this->context->language->id);
            }
            $rows[] = [
                'id' => $s['id'],
                'name' => $s['name'],
                'status' => $m->statusText($s['status']),
                'status_code' => $s['status'],
                'amount' => sprintf($m->t('%1$s %2$s'), BlokbaySubsBridge::money($s['amount'], $s['currency']), $m->periodText($s['period'])),
                'payments' => $s['length'] > 0 ? sprintf($m->t('Payments: %1$d of %2$d'), $s['payments'], $s['length']) : '',
                'next' => $next,
                'pay_url' => $payable ? $m->payUrl($open) : '',
                'can_cancel' => in_array($s['status'], ['active', 'suspended'], true),
            ];
        }
        $this->context->smarty->assign([
            'bbs' => [
                'rows' => $rows,
                'action' => $this->context->link->getModuleLink($m->name, 'account', [], true),
                'token' => Tools::getToken(false),
                't' => [
                    'title' => $m->t('Crypto subscriptions'),
                    'none' => $m->t('You have no crypto subscriptions yet.'),
                    'subscription' => $m->t('Subscription'),
                    'status' => $m->t('Status'),
                    'amount' => $m->t('Amount'),
                    'next' => $m->t('Next payment'),
                    'actions' => $m->t('Actions'),
                    'pay' => $m->t('Pay now'),
                    'cancel' => $m->t('Cancel'),
                    'cancel_q' => $m->t('Cancel this subscription?'),
                ],
            ],
        ]);
        $this->setTemplate('module:blokbaysubscriptions/views/templates/front/account.tpl');
    }

    public function getBreadcrumbLinks()
    {
        $b = parent::getBreadcrumbLinks();
        $b['links'][] = $this->addMyAccountToBreadcrumb();
        $b['links'][] = ['title' => $this->module->t('Crypto subscriptions'), 'url' => $this->context->link->getModuleLink($this->module->name, 'account', [], true)];

        return $b;
    }
}
