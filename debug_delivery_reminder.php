<?php
/**
 * Explain why a customer is / isn't a Delivery Reminder (option M) recipient on a given date.
 * Mirrors the checks in AutoresponderRecipientsDeliveryReminders + Newsletter::getAllRecipients (read-only).
 *
 * Usage (from scripts/):
 *   php debug_delivery_reminder.php --newsid=2 --date=2026-10-31 --login=customer@example.com
 */

set_time_limit(0);
require "../auth.php";

$opts = getopt('', ['newsid:', 'date:', 'login:']);
$newsId = (int)($opts['newsid'] ?? 0);
$login = $opts['login'] ?? '';
$time = strtotime(($opts['date'] ?? 'tomorrow') . ' 12:00:00');

if (!$newsId || !$login || !$time) {
    exit("Usage: php debug_delivery_reminder.php --newsid=2 --date=2026-10-31 --login=customer@example.com\n");
}

function check($label, $ok, $detail = '')
{
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $label . ($detail !== '' ? " -> $detail" : '') . "\n";
}

$newsletter = dbp::getInstance()->newsletterFactory->getById($newsId);
$now = func_set_time_on_date($time, 12, 0, 0);
$start = func_set_time_on_date($now, 0, 0, 0);
echo "Newsletter #$newsId: " . $newsletter->get('subject') . ", send date " . date('Y-m-d', $now) . "\n\n";

check('Newsletter is a Delivery Reminder (M)', $newsletter->get_autoresponse_option() == 'M', $newsletter->get_autoresponse_option());
check('Delivery_Reminders module active', isset($GLOBALS['active_modules']['Delivery_Reminders']));

// Customer
$customer = db_query_builder()
    ->select('login, email, usertype, user_active, alert_delivery, membership, store_id')
    ->from('customers')
    ->where('login = :login')
    ->setParameter('login', $login)
    ->fetch();
if (!$customer) {
    exit("[FAIL] Customer not found\n");
}
$days = array_map('trim', explode(',', str_replace('d', '0', $customer['alert_delivery'])));
check('usertype = C', $customer['usertype'] == 'C', $customer['usertype']);
check('user_active = Y', $customer['user_active'] == 'Y', $customer['user_active']);
check('alert_delivery set', $customer['alert_delivery'] != '', "'{$customer['alert_delivery']}' (days: " . implode(',', $days) . ')');

// Orders
echo "\nOrders on/after " . date('Y-m-d', $start) . ":\n";
$hiddenRouteIds = db_query_builder()->select('route_id')->from('routes')->where('is_hidden = 1')->fetchColumn();
list(, $routesWh) = $newsletter->getAllowedRoutesSQLConditions();
$skipDates = array_map('trim', explode(',', $GLOBALS['config']['Module_Settings']['reminder_skip_dates']));

$orders = db_query_builder()
    ->select('o.orderid, o.date, o.status, o.route_id, TO_DAYS(FROM_UNIXTIME(o.date)) - TO_DAYS(FROM_UNIXTIME(' . (int)$now . ')) AS diff')
    ->from('orders', 'o')
    ->where('o.login = :login AND o.date >= :start')
    ->setParameter('login', $login)
    ->setParameter('start', $start)
    ->orderBy('o.date')
    ->fetchAll();

$matching = 0;
foreach ($orders as $o) {
    $reasons = [];
    if (!in_array($o['status'], ['C', 'P', 'Q'])) {
        $reasons[] = "status {$o['status']} not in C/P/Q";
    }
    if (!in_array((string)$o['diff'], $days, true)) {
        $reasons[] = "{$o['diff']} days ahead, not in reminder days";
    }
    if (in_array($o['route_id'], $hiddenRouteIds)) {
        $reasons[] = 'route is hidden';
    }
    if ($routesWh) {
        $allowed = db_query_builder()->from('orders', 'o')
            ->where('o.orderid = :id' . $routesWh)->setParameter('id', $o['orderid'])->exists();
        if (!$allowed) {
            $reasons[] = 'route not allowed by autoresponder route settings';
        }
    }
    if ($GLOBALS['config']['dont_delete_min_orders'] != 'Y') {
        $minError = db_query_builder()->from('order_extras')
            ->where('orderid = :id AND khash IN ("ERROR_WRONG_MIN_ORDER_AMOUNT", "ERROR_WRONG_MIN_ORDER_SUBTOTAL")')
            ->setParameter('id', $o['orderid'])->exists();
        if ($minError) {
            $reasons[] = 'flagged with min order amount error';
        }
    }
    foreach ($skipDates as $sd) {
        if ($sd && strtotime($sd) && date('Y-m-d', strtotime($sd)) == date('Y-m-d', $o['date'])) {
            $reasons[] = 'delivery date is in reminder_skip_dates';
        }
    }
    $matching += $reasons ? 0 : 1;
    check("#{$o['orderid']} " . date('Y-m-d H:i', $o['date']) . " status {$o['status']} route {$o['route_id']}", !$reasons, implode('; ', $reasons));
}
if (!$orders) {
    echo "[FAIL] No orders on/after the send date\n";
}

// Newsletter audience (unsubscribe, membership, store, no-reply, etc.)
echo "\nAudience:\n";
$inAudience = in_array($login, iterator_to_array((function () use ($newsletter) {
    foreach ($newsletter->getAllRecipients(true) as $r) {
        yield $r;
    }
})(), false));
check('In newsletter audience (getAllRecipients)', $inAudience, "membership '{$customer['membership']}', store {$customer['store_id']}");

$unsubs = db_query_builder()
    ->select('listid, newsid')
    ->from('unsubscribe')
    ->where('email = :email')
    ->setParameter('email', $customer['email'])
    ->fetchAll();
foreach ($unsubs as $u) {
    echo "       unsubscribe row: listid={$u['listid']} newsid={$u['newsid']}"
        . ($u['listid'] == 0 && $u['newsid'] == 0 ? ' (ALL communications)' : '') . "\n";
}

echo "\nResult: " . ($matching && $inAudience ? 'SHOULD receive' : 'will NOT receive') . "\n";
