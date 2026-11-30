<?php
/**
 * Run only the "Automated Billing" periodic task, without dbp:cron and regardless of the task's enabled flag.
 *
 * Usage (from scripts/):
 *   php run_automated_billing.php        list routes with billing Active, run nothing
 *   php run_automated_billing.php run    run the task
 *
 * The task only queues AutomatedBillingTask per route that is past cutoff + delay and not billed this cycle;
 * the background task worker does the actual charging right after, if it is running on this server.
 */

set_time_limit(0);
require "../auth.php";

use DBP\Module\Automated_Billing\Model\AutomatedBillingRoute;

$active = AutomatedBillingRoute::getRepo()->findBy(['billingEnabled' => true]);
echo "Routes with billing Active: " . count($active) . "\n";
foreach ($active as $abRoute) {
    /** @var AutomatedBillingRoute $abRoute */
    printf(
        "  route #%d %s (delay %dd %dh %dm, balance > %s)\n",
        $abRoute->getRoute()->getRouteId(),
        $abRoute->getRoute()->getRouteName(),
        $abRoute->getAfterCutOffDays(),
        $abRoute->getAfterCutOffHours(),
        $abRoute->getAfterCutOffMinutes(),
        $abRoute->getBalance() ?: 0
    );
}

if (($argv[1] ?? '') !== 'run') {
    echo "\nNothing run. Pass 'run' to execute the task.\n";
    exit(0);
}

$model = \DBP\Model\PeriodicTask::getRepo()->findOneBy([
    'owner' => 'DBP\Module\Automated_Billing\PeriodicTask\RunAutomatedBilling',
]);
if (!$model || !$model->getOwnerInstance()) {
    echo "Automated Billing periodic task not found (is the module installed?)\n";
    exit(1);
}

echo "\nRunning '" . $model->getOwnerInstance()->getTitle() . "' ...\n";
$result = $model->getOwnerInstance()->run();
echo $result ? "Done. Check queued tasks and the Runtime Logs tab.\n" : "Task returned failure, check the error log.\n";
exit($result ? 0 : 1);
