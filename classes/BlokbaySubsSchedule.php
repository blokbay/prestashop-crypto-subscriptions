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
 * Renewal calendar of a crypto subscription: pure functions (no PrestaShop calls), unit tested on their own.
 * Same rules as the Blokbay Crypto Subscriptions plugin for WooCommerce.
 *
 * Model: the customer pays one period in advance. "next" is the end of the period already paid (due date of the next payment).
 * Some days before "next" a renewal order is created and the payment link is emailed; reminders follow after the due date; after the
 * grace period an unpaid subscription is suspended and, after more days, it expires. Nothing is ever charged automatically.
 * All times are Unix timestamps (UTC).
 */
class BlokbaySubsSchedule
{
    public const DAY = 86400;
    public const PERIODS = ['week', 'month', 'year'];

    /** Statuses that still need the hourly check. */
    public const LIVE = ['active', 'suspended', 'pending-cancel'];

    public const DEFAULTS = [
        'invoice_days' => 3,
        'reminder_days' => [0, 3],
        'grace_days' => 7,
        'expire_days' => 14,
    ];

    /**
     * Valid billing period ("month" when unknown).
     */
    public static function period($period)
    {
        return in_array($period, self::PERIODS, true) ? $period : 'month';
    }

    public static function dayOf($ts)
    {
        return (int) gmdate('j', (int) $ts);
    }

    /**
     * Adds one billing period. Months and years keep the day of the month of the start ($anchor), moved to the last day when the
     * month is shorter (31 January -> 28/29 February -> 31 March), and keep the time of day.
     */
    public static function addPeriod($ts, $period, $anchor = 0)
    {
        $ts = (int) $ts;
        $period = self::period($period);
        if ($period === 'week') {
            return $ts + 7 * self::DAY;
        }
        $anchor = ($anchor >= 1 && $anchor <= 31) ? (int) $anchor : self::dayOf($ts);
        $y = (int) gmdate('Y', $ts);
        $m = (int) gmdate('n', $ts);
        if ($period === 'year') {
            ++$y;
        } else {
            ++$m;
            if ($m > 12) {
                $m = 1;
                ++$y;
            }
        }
        $dim = (int) gmdate('t', gmmktime(0, 0, 0, $m, 1, $y));
        $d = min($anchor, $dim);

        return gmmktime((int) gmdate('G', $ts), (int) gmdate('i', $ts), (int) gmdate('s', $ts), $m, $d, $y);
    }

    /**
     * Cleans the renewal settings (whole days from 0 to 365, reminders sorted and within the grace period).
     */
    public static function config(array $cfg)
    {
        $out = self::DEFAULTS;
        foreach (['invoice_days', 'grace_days', 'expire_days'] as $k) {
            if (isset($cfg[$k]) && is_numeric($cfg[$k])) {
                $out[$k] = max(0, min(365, (int) $cfg[$k]));
            }
        }
        if (isset($cfg['reminder_days'])) {
            $out['reminder_days'] = self::daysList($cfg['reminder_days'], $out['grace_days']);
        }

        return $out;
    }

    /**
     * Reminder days from "0, 3, 5" (or an array): unique, sorted, from 0 to below $max (a reminder after the suspension would never
     * be sent: the suspension email takes its place).
     */
    public static function daysList($value, $max)
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);
        $days = [];
        foreach ($items as $v) {
            $v = trim((string) $v);
            if ($v !== '' && ctype_digit($v) && (int) $v < (int) $max) {
                $days[(int) $v] = (int) $v;
            }
        }
        sort($days);

        return array_values($days);
    }

    /**
     * Start of a subscription paid at $paidAt: the first period is paid, the next payment is due one period later.
     */
    public static function start($paidAt, $period)
    {
        $anchor = self::dayOf($paidAt);

        return ['next' => self::addPeriod($paidAt, $period, $anchor), 'anchor' => $anchor, 'payments' => 1];
    }

    /**
     * Dates after a renewal payment. Paid while active: the new period starts at the old due date (the calendar never drifts).
     * Paid while suspended: the new period starts at the payment, because the customer had no access in the meantime.
     */
    public static function afterPayment(array $sub, $paidAt)
    {
        $period = self::period(isset($sub['period']) ? $sub['period'] : '');
        if (isset($sub['status']) && $sub['status'] === 'suspended') {
            $base = max((int) $paidAt, (int) $sub['next']);
            $anchor = self::dayOf($base);
        } else {
            $base = (int) $sub['next'];
            $anchor = !empty($sub['anchor']) ? (int) $sub['anchor'] : self::dayOf($base);
        }

        return [
            'next' => self::addPeriod($base, $period, $anchor),
            'anchor' => $anchor,
            'payments' => (int) (isset($sub['payments']) ? $sub['payments'] : 0) + 1,
        ];
    }

    /**
     * True when a subscription with a fixed number of payments has received all of them.
     */
    public static function allPaid(array $sub)
    {
        $length = isset($sub['length']) ? (int) $sub['length'] : 0;

        return $length > 0 && (int) (isset($sub['payments']) ? $sub['payments'] : 0) >= $length;
    }

    /**
     * What the hourly check must do now for one subscription.
     * Fields used: status, next, renewal (open renewal order id, 0 when none), reminders (offsets already sent), suspended, payments, length.
     *
     * @return array action (none, invoice, remind, suspend, expire, end, cancel) and, for remind, the offsets to mark as sent
     */
    public static function decide(array $sub, $now, array $cfg)
    {
        $cfg = self::config($cfg);
        $status = isset($sub['status']) ? (string) $sub['status'] : '';
        $next = (int) (isset($sub['next']) ? $sub['next'] : 0);
        $now = (int) $now;
        $none = ['action' => 'none'];
        if ($status === 'pending-cancel') {
            return $now >= $next ? ['action' => 'cancel'] : $none;
        }
        if ($status === 'suspended') {
            $since = (int) (isset($sub['suspended']) ? $sub['suspended'] : 0);

            return $now >= $since + $cfg['expire_days'] * self::DAY ? ['action' => 'expire'] : $none;
        }
        if ($status !== 'active' || $next <= 0) {
            return $none;
        }
        if (self::allPaid($sub)) {
            return $now >= $next ? ['action' => 'end'] : $none;
        }
        if (empty($sub['renewal'])) {
            return $now >= $next - $cfg['invoice_days'] * self::DAY ? ['action' => 'invoice'] : $none;
        }
        if ($now >= $next + $cfg['grace_days'] * self::DAY) {
            return ['action' => 'suspend'];
        }
        $sent = array_map('intval', isset($sub['reminders']) && is_array($sub['reminders']) ? $sub['reminders'] : []);
        $due = [];
        foreach ($cfg['reminder_days'] as $d) {
            if ($now >= $next + $d * self::DAY && !in_array($d, $sent, true)) {
                $due[] = $d;
            }
        }

        // After a pause of the cron several reminders may be due: one email only, all of them marked as sent.
        return $due ? ['action' => 'remind', 'mark' => $due] : $none;
    }

    /**
     * Status after a cancellation. While the paid period runs the subscription stays usable until its end ("pending-cancel");
     * after the due date, or when suspended, it is cancelled at once. Empty string: cannot be cancelled.
     */
    public static function statusAfterCancel(array $sub, $now)
    {
        $status = isset($sub['status']) ? (string) $sub['status'] : '';
        if ($status === 'suspended' || $status === 'pending') {
            return 'cancelled';
        }
        if ($status !== 'active') {
            return '';
        }

        return (int) $now < (int) (isset($sub['next']) ? $sub['next'] : 0) ? 'pending-cancel' : 'cancelled';
    }

    /**
     * Last day on which the open renewal can be paid before the suspension (due date + grace period).
     */
    public static function payBy(array $sub, array $cfg)
    {
        $cfg = self::config($cfg);

        return (int) $sub['next'] + $cfg['grace_days'] * self::DAY;
    }

    /**
     * Date on which a suspended subscription expires.
     */
    public static function expiresAt(array $sub, array $cfg)
    {
        $cfg = self::config($cfg);

        return (int) (isset($sub['suspended']) ? $sub['suspended'] : 0) + $cfg['expire_days'] * self::DAY;
    }
}
