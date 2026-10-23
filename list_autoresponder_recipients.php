<?php
/**
 * List who a daily autoresponder will send to on a given date.
 * Uses the same recipient logic as SendDailyAutoresponderTask (read-only, sends nothing).
 *
 * Usage (from scripts/):
 *   php list_autoresponder_recipients.php --newsid=2 --date=2026-10-24 [--csv]
 */

set_time_limit(0);
require "../auth.php";

$opts = getopt('', ['newsid:', 'date:', 'csv']);
$newsId = (int)($opts['newsid'] ?? 0);
$time = strtotime(($opts['date'] ?? 'tomorrow') . ' 12:00:00');

if (!$newsId || !$time) {
    exit("Usage: php list_autoresponder_recipients.php --newsid=2 --date=2026-10-24 [--csv]\n");
}

$newsletter = dbp::getInstance()->newsletterFactory->getById($newsId);
echo "Newsletter #$newsId: " . $newsletter->get('subject')
    . " (option " . $newsletter->get_autoresponse_option() . ") for " . date('Y-m-d', $time) . "\n";

$collection = new \DBP\Collection\AutoresponderRecipientsCollection($newsId, $time);
$items = $collection->getItems();

$csv = isset($opts['csv']);
echo $csv ? "login,email,delivery_date,route_id\n" : '';

$count = 0;
foreach ($items ?: [] as $mail) {
    /** @var \DBP\Helper\Mail $mail */
    $login = $mail->getUser();
    $email = db_query_builder()
        ->select('email')
        ->from('customers')
        ->where('login = :login')
        ->setParameter('login', $login)
        ->fetchCell();
    $deliveryDate = $mail->getOrderDate() ? date('Y-m-d', $mail->getOrderDate()) : '';
    $row = [$login, $email, $deliveryDate, $mail->getRouteId()];

    echo $csv ? implode(',', $row) . "\n" : implode("\t", $row) . "\n";
    $count++;
}

echo ($csv ? '' : "\n") . "Total: $count\n";
