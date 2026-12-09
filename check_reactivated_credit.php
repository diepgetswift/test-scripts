<?php
/**
 * DBP-10298: list customers affected by the missing credit on reactivation: reactivated during an
 * active recurring credit subscription (CNP membership) without a credit payment for the current cycle.
 * RecreateExpiredCredit skips inactive customers, so a customer inactive over a renewal day
 * came back without the new cycle's credit until the next renewal.
 *
 * Read only: SELECT queries, nothing is written or sent.
 *
 * Usage (from the scripts folder):
 *   php check_reactivated_credit.php [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] > reactivated_credit.csv
 *   --from  default 6 months ago, --to default today
 *
 * Activations come from dbp_actions_log (Advanced_Logging must be enabled):
 *   type 8  ACTIONSLOG_USER_ACTIVATED (UserInfo::activate(), Activate buttons)
 *   type 20 ACTIONSLOG_USERINFO_UPDATED with changed_user_active to "Y" (profile save)
 * Activations made without either log (direct SQL, imports) are not found. Deactivation logs are
 * not used: the log keeps only 2-3 months, so the deactivation is often already deleted.
 *
 * One row per affected reactivation. credit_added_later: a credit payment added later in the same
 * cycle (by an admin), before the next renewal; empty when the customer waited for the renewal.
 *
 * Caveats: user_credit keeps only the current settings (start/end/frequency/amount), not their history.
 *
 * Self-contained: meant to run on production BEFORE the DBP-10298 changes are deployed, so it uses
 * no DBP-10298 code and follows the renewal rule of the RecreateExpiredCredit cron as deployed
 * before cfa055c461 (monthly renews only on the same day of month, months without it are skipped).
 */

set_time_limit(0);
require "../auth.php";

$options = getopt('', ['from:', 'to:', 'all']);
$from = func_set_time_on_date(isset($options['from']) ? strtotime($options['from']) : strtotime('-6 months'));
$to = func_set_time_on_date(isset($options['to']) ? strtotime($options['to']) : time(), 23, 59, 59);

if (!$from || !$to || $from > $to) {
    fwrite(STDERR, "Invalid --from / --to\n");
    exit(1);
}

const LOG_ACTIVATED = 8;
const LOG_USERINFO_UPDATED = 20;

/**
 * Whether the pre-cfa055c461 RecreateExpiredCredit cron renewed the credit on $day.
 *
 * @param int $startDate Credit start_date at 00:00:00
 * @param string $frequency
 * @param int $day Unix timestamp at 00:00:00
 * @return bool
 */
function old_cron_renews_on($startDate, $frequency, $day)
{
    if ($day <= $startDate) {
        return false;
    }
    $dayDiff = round(($day - $startDate) / 86400);
    if ($frequency === 'weekly') {
        return $dayDiff % 7 === 0;
    }
    if ($frequency === 'bi-weekly') {
        return $dayDiff % 14 === 0;
    }
    if ($frequency === 'monthly') {
        return date('d', $day) === date('d', $startDate);
    }
    return false;
}

/**
 * Start of the cycle containing $day (last renewal day or start_date), and the next renewal day
 * (0 when none within 62 days, e.g. an unknown frequency).
 *
 * @param int $startDate Credit start_date at 00:00:00
 * @param string $frequency
 * @param int $day Unix timestamp at 00:00:00
 * @return int[] [cycle start, next renewal]
 */
function old_cron_cycle($startDate, $frequency, $day)
{
    $cycleStart = $startDate;
    for ($d = $day; $d > $startDate; $d = strtotime('-1 day', $d)) {
        if (old_cron_renews_on($startDate, $frequency, $d)) {
            $cycleStart = $d;
            break;
        }
    }

    $nextRenewal = 0;
    for ($i = 1, $d = strtotime('+1 day', $day); $i <= 62; $i++, $d = strtotime('+1 day', $d)) {
        if (old_cron_renews_on($startDate, $frequency, $d)) {
            $nextRenewal = $d;
            break;
        }
    }

    return [$cycleStart, $nextRenewal];
}

/**
 * @param string $logString login:x|by_admin:y|changed_user_active:a:2:{...}|backtrace:...
 * @return array [by_admin, old user_active or null, new user_active or null]
 */
function parse_log_string($logString)
{
    $byAdmin = preg_match('/(?:^|\|)by_admin:([^|]*)/', $logString, $m) ? $m[1] : '';
    $old = $new = null;
    if (preg_match('/(?:^|\|)changed_user_active:(a:2:\{.*?;\})/', $logString, $m)) {
        $values = @unserialize($m[1]);
        if (is_array($values)) {
            [$old, $new] = [(string)$values[0], (string)$values[1]];
        }
    }
    return [$byAdmin, $old, $new];
}

// Activation events of customers with a recurring credit. No SQL join:
// actions_log.login and user_credit.login can have different collations
$creditLogins = db_query_builder()
    ->select('login')
    ->from('user_credit')
    ->where('is_recurring = "Y"')
    ->fetchColumn();

$rows = [];
foreach (array_chunk($creditLogins, 500) as $logins) {
    $chunkRows = db_query_builder()
        ->select('login, log_date, log_subtype, log_string')
        ->from('actions_log')
        ->where('login IN (:logins)')
        ->setParameter('logins', $logins, \Doctrine\DBAL\Connection::PARAM_STR_ARRAY)
        ->andWhere('log_date BETWEEN :from AND :to')
        ->andWhere('(log_subtype = ' . LOG_ACTIVATED . ' OR (log_subtype = ' . LOG_USERINFO_UPDATED . ' AND log_string LIKE "%|changed_user_active:%"))')
        ->setParameter('from', $from)
        ->setParameter('to', $to)
        ->orderBy('login')
        ->addOrderBy('log_date')
        ->fetchAll();
    $rows = array_merge($rows, $chunkRows);
}

$events = [];
foreach ($rows as $row) {
    [$byAdmin, $old, $new] = parse_log_string($row['log_string']);

    if ((int)$row['log_subtype'] === LOG_USERINFO_UPDATED && !($new === 'Y' && $old !== 'Y')) {
        continue;
    }

    $events[$row['login']][] = [
        'time'     => (int)$row['log_date'],
        'source'   => (int)$row['log_subtype'] === LOG_USERINFO_UPDATED ? 'profile' : 'activate',
        'by_admin' => $byAdmin,
    ];
}

$out = fopen('php://output', 'w');
fputcsv($out, [
    'login', 'activated_at', 'source', 'by_admin', 'membership',
    'frequency', 'amount', 'credit_start', 'credit_end', 'cycle_start', 'next_renewal',
    'last_credit_payment', 'credit_added_later', 'user_active_now',
]);

$affectedRows = 0;
$affectedLogins = [];
$formatDate = function ($time, $withTime = false) {
    return $time ? date($withTime ? 'Y-m-d H:i:s' : 'Y-m-d', $time) : '';
};
$creditPaymentsSql = 'payment_login = :login AND payment_type = "T" AND payment_notes = "Credit Subscription"';

foreach ($events as $login => $loginEvents) {
    $credit = db_query_builder()
        ->select('uc.*, c.membership, c.user_active')
        ->from('user_credit', 'uc')
        ->leftJoin('uc', 'customers', 'c', 'c.login = uc.login')
        ->where('uc.login = :login')
        ->setParameter('login', $login)
        ->fetch();
    if (!$credit) {
        continue;
    }

    $lastActivation = 0;
    foreach ($loginEvents as $event) {
        // Same activation logged twice (activate() plus a profile save)
        if ($event['time'] - $lastActivation < 300) {
            continue;
        }
        $lastActivation = $event['time'];

        $dayStart = func_set_time_on_date($event['time']);
        $startDate = func_set_time_on_date($credit['start_date']);
        $endDate = func_set_time_on_date($credit['end_date'], 23, 59, 59);

        // Credit not running on the activation day, or not a credit membership (the cron skips it)
        if ($dayStart < $startDate || $dayStart > $endDate || !func_is_cnp_membership($credit['membership'])) {
            continue;
        }

        [$cycleStart, $nextRenewal] = old_cron_cycle($startDate, $credit['frequency'], $dayStart);
        $nextRenewalLimit = $nextRenewal ?: $endDate + 1;

        $paymentBefore = db_query_builder()
            ->select('MAX(payment_date)')
            ->from('payments')
            ->where($creditPaymentsSql)
            ->andWhere('payment_date <= :time')
            ->setParameter('login', $login)
            ->setParameter('time', $event['time'])
            ->fetchCell();

        // Had the current cycle's credit: not affected
        if ($paymentBefore && $paymentBefore >= $cycleStart) {
            continue;
        }

        $paymentAfter = db_query_builder()
            ->select('MIN(payment_date)')
            ->from('payments')
            ->where($creditPaymentsSql)
            ->andWhere('payment_date > :time AND payment_date < :next_renewal')
            ->setParameter('login', $login)
            ->setParameter('time', $event['time'])
            ->setParameter('next_renewal', $nextRenewalLimit)
            ->fetchCell();

        $affectedRows++;
        $affectedLogins[$login] = true;

        fputcsv($out, [
            $login,
            $formatDate($event['time'], true),
            $event['source'],
            $event['by_admin'],
            $credit['membership'],
            $credit['frequency'],
            $credit['amount'],
            $formatDate($startDate),
            $formatDate($endDate),
            $formatDate($cycleStart),
            $formatDate($nextRenewal),
            $formatDate($paymentBefore),
            $formatDate($paymentAfter),
            $credit['user_active'],
        ]);
    }
}

fclose($out);

fwrite(STDERR, sprintf(
    "%s to %s: %d affected customers (%d reactivations), out of %d customers with activation logs and a recurring credit\n",
    date('Y-m-d', $from),
    date('Y-m-d', $to),
    count($affectedLogins),
    $affectedRows,
    count($events)
));
