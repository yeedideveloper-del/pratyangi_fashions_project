<?php
declare(strict_types=1);

// p13: 390 shots (in stock + size tab + pincode, out of stock + notify, bag + Shipping row) against the LOCAL scratch ERP (.tmp\erp_p9 on 127.0.0.1:8097, one active test coupon). Not pass/fail.
// Run: tools\run_db.ps1 -Only browser_p13_shots_test   (needs PF_P9_ERP_CONFIG = the scratch ERP's test-only config.php)
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$erpCfg = require (string) getenv('PF_P9_ERP_CONFIG'); // test-only keys, never printed
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$out = dirname(__DIR__) . '/.claude/snapshots/p13/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p13s_');
$setup = Helpers::app(Helpers::config(['SMS_ENABLED' => 'false', 'MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), new FixedClock((float) time()), new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', new FixedClock((float) time())), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Test Buyer', 'email' => 'p13shots' . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
$router = BrowserRig::router($tmp);
$wrap = static function (string $path, int $w, int $h, string $bagSku = "IT SAR 2/B") use ($tmp): void {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><script>localStorage.setItem("pratyangi-demo-bag", JSON.stringify([{ id: ' . json_encode($bagSku) . ', quantity: 1 }]));</script>'
        . '<iframe src="' . $path . '" style="width:' . $w . 'px;height:' . $h . 'px;border:0;display:block"></iframe>');
};
$shoot = static function (string $file, int $w, int $h, int $port) use ($chrome): bool {
    $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=9000', '--window-size=' . max($w, 600) . ',' . $h,
        '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:' . $port . '/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
    $p === false ?: proc_close($p);
    return is_file($file);
};
$server = BrowserRig::serve($router, 8296, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => $cookie, 'PF_CC_ALL' => '1', 'PF_CC_PAY' => '1',
    'PF_CC_ERP_URL' => 'http://127.0.0.1:8097', 'PF_CC_ERP_KEY' => $erpCfg['api']['catalogue_key'], 'PF_CC_ERP_OKEY' => $erpCfg['api']['order_ingest_key']]);
try {
    $in = \Pratyangi\Web\CatalogLinks::productHref('IT-SAR-1');
    $out2 = \Pratyangi\Web\CatalogLinks::productHref('IT-KUR-1');
    foreach ([['product-instock-390', $in, 'IT SAR 2/B'], ['product-outofstock-390', $out2, 'IT SAR 2/B'], ['bag-390', '/bag', 'IT-FRAC-1']] as [$name, $path, $bag]) {
        $wrap($path, 390, 2400, $bag);
        echo ($shoot("$out/$name.png", 390, 2400, 8296) ? 'saved ' : 'MISSING ') . $name . "
";
    }
} finally {
    BrowserRig::stop($server);
}
