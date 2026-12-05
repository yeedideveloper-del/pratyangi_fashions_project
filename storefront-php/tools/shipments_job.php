<?php
declare(strict_types=1);

// DL2: the courier job, for cron (every 15-30 minutes): php tools/shipments_job.php
// 1. creates the Shiprocket order of every paid, placed order that has none yet (new, failed earlier, or a stale claim), at most 10 tries per order;
// 2. polls tracking for waybills assigned in the Shiprocket panel (none until courier assignment is automated) and moves orders along Packed > Shipped > Out for delivery > Delivered (or Returned to sender),
//    sending each status's email + SMS once. Prints counts only, never customer data or the login. Shiprocket not set = does nothing.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

$app = Pratyangi\App::create(Pratyangi\Config::load());
if (in_array('--dry-run', $argv, true)) { // SMS-FIX-2: what the next run WOULD send; reads only (no DB write, no SMS, no email), no phone numbers
    foreach ($app->dryRunRecentOrders() as $r) {
        echo "{$r['orderNo']} | ERP: {$r['erp']} | would send: {$r['would']} | already sent: {$r['sent']}\n";
    }
    foreach ($app->dryRunBackInStock() as $line) { // SMS-BIS-1: back-in-stock SMS the next catalogue refresh would send
        echo "back in stock: {$line}
";
    }
    exit(0);
}
// SMS-FIX-1: the ERP status of recent paid orders (Shiprocket's webhook only reaches the ERP), each step's email + SMS once. Counts only.
$c = $app->syncRecentOrders();
try { // BIS-1b: back-in-stock email + SMS without waiting for a site visit
    echo 'back in stock sent: ' . $app->runBackInStock() . "
";
} catch (\Throwable $e) {
    echo 'back in stock: catalogue unavailable (' . get_class($e) . ")
";
}
echo "order status checked: {$c['checked']}, sms sent: {$c['sms_sent']}, errors: {$c['errors']}\n";

$shipments = $app->shipments();
if ($shipments === null) {
    echo "DELHIVERY_MODE is off: nothing to do\n";
    exit(0);
}
echo 'shipments tried: ' . $shipments->retryPending() . "\n";
echo 'status changes: ' . $shipments->poll() . "\n";
