<?php
declare(strict_types=1);

// p9b: coupon screenshots against the LOCAL scratch ERP (.tmp\erp_p9 on 127.0.0.1:8097, one active test coupon). Not pass/fail.
// Run: tools\run_db.ps1 -Only browser_p9_shots_test   (needs PF_P9_ERP_CONFIG = the scratch ERP's test-only config.php)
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
$out = dirname(__DIR__) . '/.claude/snapshots/2026-11-15-p9/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p9s_');
$setup = Helpers::app(Helpers::config(['SMS_ENABLED' => 'false', 'MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), new FixedClock((float) time()), new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', new FixedClock((float) time())), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Test Buyer', 'email' => 'p9shots' . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
$router = BrowserRig::router($tmp);
$wrap = static function (string $path, int $w, int $h) use ($tmp): void {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><script>localStorage.setItem("pratyangi-demo-bag", JSON.stringify([{ id: "IT SAR 2/B", quantity: 1 }]));</script>'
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
    $product = \Pratyangi\Web\CatalogLinks::productHref('IT-SAR-1');
    foreach ([['home-offers-390', '/#offers', 390, 1400], ['home-offers-1440', '/#offers', 1440, 1100], ['product-strip-390', $product, 390, 1500], ['bag-chips-390', '/bag', 390, 1600]] as [$name, $path, $w, $h]) {
        $wrap($path, $w, $h);
        echo ($shoot("$out/$name.png", $w, $h, 8296) ? 'saved ' : 'MISSING ') . $name . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
