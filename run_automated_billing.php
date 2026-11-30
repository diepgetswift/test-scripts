<?php
/**
 * Run one Automated Billing periodic task by hand, without dbp:cron and regardless of the task's enabled flag.
 *
 * Usage (from scripts/):
 *   php run_automated_billing.php           list Active routes and pending retry attempts, run nothing
 *   php run_automated_billing.php run       run "Automated Billing" (first billing per route)
 *   php run_automated_billing.php attempt   run "Automated Billing Attempt" (retries of declined customers)
 *
 * Both tasks only queue background tasks; the task worker does the actual charging right after,
 * if it is running on this server.
 */

set_time_limit(0);
require "../auth.php";

use DBP\Module\Automated_Billing\Model\AutomatedBillingAttempt;
use DBP\Module\Automated_Billing\Model\AutomatedBillingRoute;

global $config;

$tasks = [
    'run'     => 'DBP\Module\Automated_Billing\PeriodicTask\RunAutomatedBilling',
    'attempt' => 'DBP\Module\Automated_Billing\PeriodicTask\RunAttemptBilling',
];

$active = AutomatedBillingRoute::getRepo()->findBy(['billingEnabled' => true]);
echo "Routes with billing Active: " . count($active) . "\n";
foreach ($active as $abRoute) {
    /** @var AutomatedBillingRoute $abRoute */
    $retry = $abRoute->getRetrySetting();
    printf(
        "  route #%d %s (delay %dd %dh %dm, balance > %s, retry %s)\n",
        $abRoute->getRoute()->getRouteId(),
        $abRoute->getRoute()->getRouteName(),
        $abRoute->getAfterCutOffDays(),
        $abRoute->getAfterCutOffHours(),
        $abRoute->getAfterCutOffMinutes(),
        $abRoute->getBalance() ?: 0,
        ($retry && $retry->isRetryEnabled())
            ? sprintf(
                'on: %d x every %dd %dh %dm',
                $retry->getRetryNumbers(),
                $retry->getRetryDays(),
                $retry->getRetryHours(),
                $retry->getRetryMinutes()
            )
            : 'off'
    );
}

$retryAttemptsOn = ($config['Automated_Billing']['ab_enable_retry_attempts'] ?? 'N') === 'Y';
echo "\nab_enable_retry_attempts (Enable automated dunning settings): " . ($retryAttemptsOn ? 'Y' : 'N') . "\n";

// Pending retries: what the Attempt task can pick up
$pending = AutomatedBillingAttempt::getRepo()->findBy(['isCompleted' => false], ['nextRunAt' => 'ASC']);
$now = new \DateTime();
$windowEnd = (clone $now)->add(new \DateInterval('PT30M'));
echo "Pending (not completed) attempts: " . count($pending) . "\n";
foreach ($pending as $attempt) {
    /** @var AutomatedBillingAttempt $attempt */
    $nextRunAt = $attempt->getNextRunAt();
    if (!$attempt->getParentBatchId()) {
        $note = 'initial attempt, not a retry';
    } elseif ($attempt->getIsRunning()) {
        $note = 'running';
    } elseif ($nextRunAt < $now) {
        $note = 'MISSED: next_run_at is in the past, the Attempt task will never pick it up';
    } elseif ($nextRunAt <= $windowEnd) {
        $note = 'due: picked up if the Attempt task runs now';
    } else {
        $note = 'not due yet';
    }
    $route = $attempt->getAutomatedBillingRoute();
    printf(
        "  attempt #%d route #%s count %d parent batch %s next_run_at %s -> %s\n",
        $attempt->getId(),
        $route ? $route->getRoute()->getRouteId() : '?',
        $attempt->getAttemptCount(),
        $attempt->getParentBatchId() ?: '-',
        $nextRunAt ? $nextRunAt->format('Y-m-d H:i:s') : '-',
        $note
    );
}

$mode = $argv[1] ?? '';
if (!isset($tasks[$mode])) {
    echo "\nNothing run. Pass 'run' (Automated Billing) or 'attempt' (Automated Billing Attempt).\n";
    exit(0);
}

if ($mode === 'attempt' && !$retryAttemptsOn) {
    echo "\nab_enable_retry_attempts is N: the Attempt task would do nothing. Enable it first.\n";
    exit(1);
}

$model = \DBP\Model\PeriodicTask::getRepo()->findOneBy(['owner' => $tasks[$mode]]);
if (!$model || !$model->getOwnerInstance()) {
    echo "Periodic task {$tasks[$mode]} not found (is the module installed?)\n";
    exit(1);
}

echo "\nRunning '" . $model->getOwnerInstance()->getTitle() . "' ...\n";
$result = $model->getOwnerInstance()->run();
echo $result ? "Done. Check queued tasks and the Runtime Logs tab.\n" : "Task returned failure, check the error log.\n";
exit($result ? 0 : 1);
