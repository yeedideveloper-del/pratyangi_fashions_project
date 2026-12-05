<?php
// EP3 test helper: loads the exact v50 ErpClient.php (from dist\pratyangi-live_v50.zip) before the autoloader can load the new one,
// then prints shopSarees() as JSON. Usage: php run_client.php <fake ERP base url> <key>
declare(strict_types=1);
require dirname(__DIR__, 3) . '/app/bootstrap.php'; // autoloader only; ErpClient is not loaded yet
require __DIR__ . '/ErpClient.php'; // v50 class wins
$c = new Pratyangi\Erp\ErpClient($argv[1], $argv[2], null, 'offer-else-retail', 'exclusive', 3000);
echo json_encode($c->shopSarees());
