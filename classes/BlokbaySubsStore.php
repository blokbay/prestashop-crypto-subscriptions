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
 * Tables of the module: subscription products, subscriptions, renewal orders and Blokbay payments.
 */
class BlokbaySubsStore
{
    public const STATUSES = ['pending', 'active', 'suspended', 'pending-cancel', 'cancelled', 'expired', 'ended'];

    public static function t($name)
    {
        return '`' . _DB_PREFIX_ . $name . '`';
    }

    public static function install()
    {
        $engine = _MYSQL_ENGINE_;
        $sql = [
            'CREATE TABLE IF NOT EXISTS ' . self::t('blokbaysubs_product') . ' (
                `id_product` INT UNSIGNED NOT NULL PRIMARY KEY,
                `period` VARCHAR(8) NOT NULL,
                `length` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_upd` DATETIME NOT NULL
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS ' . self::t('blokbaysubs_subscription') . ' (
                `id_subscription` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 1,
                `id_customer` INT UNSIGNED NOT NULL,
                `id_lang` INT UNSIGNED NOT NULL DEFAULT 0,
                `email` VARCHAR(255) NOT NULL DEFAULT \'\',
                `id_product` INT UNSIGNED NOT NULL,
                `id_product_attribute` INT UNSIGNED NOT NULL DEFAULT 0,
                `name` VARCHAR(255) NOT NULL DEFAULT \'\',
                `qty` INT UNSIGNED NOT NULL DEFAULT 1,
                `unit_price_te` DECIMAL(20,6) NOT NULL DEFAULT 0,
                `amount` VARCHAR(32) NOT NULL DEFAULT \'\',
                `id_currency` INT UNSIGNED NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `period` VARCHAR(8) NOT NULL,
                `length` INT UNSIGNED NOT NULL DEFAULT 0,
                `payments` INT UNSIGNED NOT NULL DEFAULT 0,
                `anchor` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `next` INT UNSIGNED NOT NULL DEFAULT 0,
                `status` VARCHAR(16) NOT NULL,
                `renewal` INT UNSIGNED NOT NULL DEFAULT 0,
                `reminders` VARCHAR(255) NOT NULL DEFAULT \'[]\',
                `suspended` INT UNSIGNED NOT NULL DEFAULT 0,
                `parent` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_address_delivery` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_address_invoice` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_carrier` INT UNSIGNED NOT NULL DEFAULT 0,
                `started` INT UNSIGNED NOT NULL DEFAULT 0,
                `ended` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_add` DATETIME NOT NULL,
                `date_upd` DATETIME NOT NULL,
                KEY `status` (`status`),
                KEY `id_customer` (`id_customer`),
                KEY `parent` (`parent`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS ' . self::t('blokbaysubs_renewal') . ' (
                `id_order` INT UNSIGNED NOT NULL PRIMARY KEY,
                `id_subscription` INT UNSIGNED NOT NULL,
                `due` INT UNSIGNED NOT NULL DEFAULT 0,
                `applied` INT UNSIGNED NOT NULL DEFAULT 0,
                KEY `id_subscription` (`id_subscription`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS ' . self::t('blokbaysubs_payment') . ' (
                `payment_id` VARCHAR(64) NOT NULL PRIMARY KEY,
                `id_order` INT UNSIGNED NOT NULL,
                `amount` VARCHAR(32) NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `created_at` DATETIME NOT NULL,
                KEY `id_order` (`id_order`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
            self::claimTableSql(),
        ];
        foreach ($sql as $q) {
            if (!Db::getInstance()->execute($q)) {
                return false;
            }
        }

        return true;
    }

    public static function uninstall()
    {
        foreach (['blokbaysubs_product', 'blokbaysubs_subscription', 'blokbaysubs_renewal', 'blokbaysubs_payment', 'blokbaysubs_claim'] as $t) {
            Db::getInstance()->execute('DROP TABLE IF EXISTS ' . self::t($t));
        }

        return true;
    }

    /* Subscription products */

    public static function productPlan($idProduct)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::t('blokbaysubs_product') . ' WHERE `id_product` = ' . (int) $idProduct);

        return $row ? ['id_product' => (int) $row['id_product'], 'period' => BlokbaySubsSchedule::period($row['period']), 'length' => (int) $row['length']] : null;
    }

    public static function products()
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM ' . self::t('blokbaysubs_product') . ' ORDER BY `id_product`');

        return is_array($rows) ? $rows : [];
    }

    public static function saveProduct($idProduct, $period, $length)
    {
        return Db::getInstance()->insert('blokbaysubs_product', [
            'id_product' => (int) $idProduct,
            'period' => pSQL(BlokbaySubsSchedule::period($period)),
            'length' => max(0, min(1000, (int) $length)),
            'date_upd' => date('Y-m-d H:i:s'),
        ], false, true, Db::REPLACE);
    }

    public static function deleteProduct($idProduct)
    {
        return Db::getInstance()->delete('blokbaysubs_product', '`id_product` = ' . (int) $idProduct);
    }

    /* Subscriptions */

    public static function create(array $data)
    {
        $now = date('Y-m-d H:i:s');
        $row = [];
        foreach ($data as $k => $v) {
            $row[$k] = is_int($v) ? $v : pSQL((string) $v);
        }
        $row['reminders'] = '[]';
        $row['date_add'] = $now;
        $row['date_upd'] = $now;
        if (!Db::getInstance()->insert('blokbaysubs_subscription', $row)) {
            return 0;
        }

        return (int) Db::getInstance()->Insert_ID();
    }

    public static function get($id)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::t('blokbaysubs_subscription') . ' WHERE `id_subscription` = ' . (int) $id);

        return $row ? self::row($row) : null;
    }

    private static function row(array $row)
    {
        foreach (['id_subscription', 'id_shop', 'id_customer', 'id_lang', 'id_product', 'id_product_attribute', 'qty', 'id_currency', 'length', 'payments', 'anchor', 'next', 'renewal', 'suspended', 'parent', 'id_address_delivery', 'id_address_invoice', 'id_carrier', 'started', 'ended'] as $k) {
            $row[$k] = (int) $row[$k];
        }
        $rem = json_decode((string) $row['reminders'], true);
        $row['reminders'] = is_array($rem) ? array_map('intval', $rem) : [];
        $row['id'] = $row['id_subscription'];

        return $row;
    }

    public static function update($id, array $data)
    {
        $row = [];
        foreach ($data as $k => $v) {
            if ($k === 'reminders') {
                $v = json_encode(array_values(array_unique(array_map('intval', (array) $v))));
            }
            $row[$k] = is_int($v) ? $v : pSQL((string) $v);
        }
        $row['date_upd'] = date('Y-m-d H:i:s');

        return Db::getInstance()->update('blokbaysubs_subscription', $row, '`id_subscription` = ' . (int) $id);
    }

    public static function liveIds($limit = 500)
    {
        $in = implode(',', array_map(function ($s) {
            return '\'' . pSQL($s) . '\'';
        }, BlokbaySubsSchedule::LIVE));
        $rows = Db::getInstance()->executeS('SELECT `id_subscription` FROM ' . self::t('blokbaysubs_subscription') . ' WHERE `status` IN (' . $in . ') ORDER BY `next` LIMIT ' . (int) $limit);

        return is_array($rows) ? array_map('intval', array_column($rows, 'id_subscription')) : [];
    }

    public static function forCustomer($idCustomer)
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM ' . self::t('blokbaysubs_subscription') . ' WHERE `id_customer` = ' . (int) $idCustomer . ' ORDER BY `id_subscription` DESC LIMIT 100');

        return is_array($rows) ? array_map([__CLASS__, 'row'], $rows) : [];
    }

    public static function latest($limit = 200)
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM ' . self::t('blokbaysubs_subscription') . ' ORDER BY `id_subscription` DESC LIMIT ' . (int) $limit);

        return is_array($rows) ? array_map([__CLASS__, 'row'], $rows) : [];
    }

    public static function countByStatus()
    {
        $rows = Db::getInstance()->executeS('SELECT `status`, COUNT(*) AS n FROM ' . self::t('blokbaysubs_subscription') . ' GROUP BY `status`');
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $out[$r['status']] = (int) $r['n'];
        }

        return $out;
    }

    public static function hasParent($idOrder)
    {
        return (bool) Db::getInstance()->getValue('SELECT 1 FROM ' . self::t('blokbaysubs_subscription') . ' WHERE `parent` = ' . (int) $idOrder);
    }

    /* One set of subscriptions per order */

    private static function claimTableSql()
    {
        return 'CREATE TABLE IF NOT EXISTS ' . self::t('blokbaysubs_claim') . ' (
                `id_order` INT UNSIGNED NOT NULL PRIMARY KEY
            ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';
    }

    /**
     * Atomic claim of an order (primary key): false when another request already claimed it. Installations made before the table
     * existed create it at their first paid order (only when the insert fails, so no table statement runs on every order).
     */
    public static function claimOrder($idOrder)
    {
        $insert = 'INSERT IGNORE INTO ' . self::t('blokbaysubs_claim') . ' (`id_order`) VALUES (' . (int) $idOrder . ')';
        try {
            $ok = Db::getInstance()->execute($insert);
        } catch (Exception $e) {
            $ok = false;
        }
        if (!$ok) {
            Db::getInstance()->execute(self::claimTableSql());
            Db::getInstance()->execute($insert);
        }

        return Db::getInstance()->Affected_Rows() > 0;
    }

    public static function releaseOrder($idOrder)
    {
        return Db::getInstance()->execute('DELETE FROM ' . self::t('blokbaysubs_claim') . ' WHERE `id_order` = ' . (int) $idOrder);
    }

    /* Renewal orders */

    public static function addRenewal($idOrder, $idSub, $due)
    {
        return Db::getInstance()->insert('blokbaysubs_renewal', ['id_order' => (int) $idOrder, 'id_subscription' => (int) $idSub, 'due' => (int) $due, 'applied' => 0], false, true, Db::REPLACE);
    }

    public static function renewal($idOrder)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::t('blokbaysubs_renewal') . ' WHERE `id_order` = ' . (int) $idOrder);

        return $row ? array_map('intval', $row) : null;
    }

    /**
     * Marks a renewal order as applied; false when it was already applied (so a payment renews the subscription only once).
     */
    public static function claimRenewal($idOrder)
    {
        Db::getInstance()->update('blokbaysubs_renewal', ['applied' => time()], '`id_order` = ' . (int) $idOrder . ' AND `applied` = 0');

        return Db::getInstance()->Affected_Rows() > 0;
    }

    /* Blokbay payments */

    public static function addPayment($paymentId, $idOrder, $amount, $currency)
    {
        return Db::getInstance()->insert('blokbaysubs_payment', [
            'payment_id' => pSQL($paymentId),
            'id_order' => (int) $idOrder,
            'amount' => pSQL($amount),
            'currency' => pSQL($currency),
            'created_at' => date('Y-m-d H:i:s'),
        ], false, true, Db::REPLACE);
    }

    public static function payment($paymentId)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::t('blokbaysubs_payment') . ' WHERE `payment_id` = \'' . pSQL((string) $paymentId) . '\'');

        return $row ?: null;
    }

    public static function lastPaymentOf($idOrder)
    {
        return (string) Db::getInstance()->getValue('SELECT `payment_id` FROM ' . self::t('blokbaysubs_payment') . ' WHERE `id_order` = ' . (int) $idOrder . ' ORDER BY `created_at` DESC');
    }
}
