<?php
declare(strict_types=1);

// p14 B3: hamburger 390 open, home Shop by Category 390 + 1440 against the LOCAL scratch ERP (.tmp\erp_p9 on 127.0.0.1:8097, one active test coupon). Not pass/fail.
// Run: tools\run_db.ps1 -Only browser_p14_shots_test   (needs PF_P9_ERP_CONFIG = the scratch ERP's test-only config.php)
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
$out = dirname(__DIR__) . '/.claude/snapshots/2026-11-15-p14b3/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p14s_');
$setup = Helpers::app(Helpers::config(['SMS_ENABLED' => 'false', 'MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), new FixedClock((float) time()), new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', new FixedClock((float) time())), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Test Buyer', 'email' => 'p14shots' . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
$router = BrowserRig::router($tmp);
$wrap = static function (string $path, int $w, int $h, string $js = "") use ($tmp): void {
    file_put_contents($tmp . "/wrap.html", "<!doctype html><body style=\"margin:0\"><iframe id=f src=\"$path\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\" onload=\"$js\"></iframe>");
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
    $open = "setTimeout(function(){var d=document.getElementById(&quot;f&quot;).contentDocument;d.querySelector(&quot;[data-pf=shop-toggle]&quot;).click();},500)";
    $cat = "setTimeout(function(){var d=document.getElementById(&quot;f&quot;).contentDocument;d.getElementById(&quot;categories&quot;).scrollIntoView();},500)";
    foreach ([["hamburger-open-390", "/", 390, 900, $open], ["home-tiles-390", "/", 390, 900, $cat], ["home-tiles-1440", "/", 1440, 900, $cat]] as [$name, $path, $w, $h, $js]) {
        $wrap($path, $w, $h, $js);
        echo ($shoot("$out/$name.png", $w, $h, 8296) ? "saved " : "MISSING ") . $name . "
";
    }
} finally {
    BrowserRig::stop($server);
}
