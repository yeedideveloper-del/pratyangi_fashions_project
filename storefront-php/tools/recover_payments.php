<?php
declare(strict_types=1);

// SF4: the payment recovery job, for cron every 5 minutes: php tools/recover_payments.php
// PAYMENT_PENDING orders older than 10 minutes: Razorpay is asked for the order's payments; a captured one completes the order exactly like the
// browser's verify (paid, ERP order, SMS, email); none after 30 minutes -> PAYMENT_EXPIRED. A lock file stops two runs overlapping.
// Prints counts only, never customer data or keys. CLI only.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$lockFile = getenv('PF_RECOVER_LOCK') ?: dirname(__DIR__) . '/cache/recover_payments.lock'; // tests point this at their own folder
@mkdir(dirname($lockFile), 0775, true); // the zip carries no cache/ contents
$lock = @fopen($lockFile, 'c');
if ($lock === false) {
    fwrite(STDERR, "cannot open the lock file\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo "another recovery run is still active: skipped\n";
    exit(0);
}
try {
    require dirname(__DIR__) . '/app/bootstrap.php';
    $config = Pratyangi\Config::load();
    if (!$config->paymentsEnabled) {
        echo "PAYMENTS_ENABLED is off: nothing to do\n";
        exit(0);
    }
    $counts = Pratyangi\App::create($config)->paymentService()->recover();
    echo 'recovery: ' . ($counts === [] ? 'nothing pending' : implode(', ', array_map(static fn (string $k, int $n): string => $k . '=' . $n, array_keys($counts), $counts))) . "\n";
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
