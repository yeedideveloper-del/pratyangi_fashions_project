<?php
declare(strict_types=1);

// p15: hamburger 390 (Accessories group), My Orders 390 (Shipped + Track), order detail 390 (timeline) against the LOCAL scratch ERP (.tmp\erp_p9 on 127.0.0.1:8097, one active test coupon). Not pass/fail.
// Run: tools\run_db.ps1 -Only browser_p15_shots_test   (needs PF_P9_ERP_CONFIG = the scratch ERP's test-only config.php)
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
$out = dirname(__DIR__) . '/.claude/snapshots/2026-11-16-p15/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p15s_');
$setup = Helpers::app(Helpers::config(['SMS_ENABLED' => 'false', 'MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), new FixedClock((float) time()), new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', new FixedClock((float) time())), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Test Buyer', 'email' => 'p15shots' . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
// p15: one real paid order, shipped per the ERP (saveTracking = what App::trackOrder stores; last_tracked_at = now so the page does not re-ask the ERP)
$clock = new FixedClock((float) time());
$custId = (int) $pdo->query("SELECT id FROM shop_customers ORDER BY id DESC LIMIT 1")->fetchColumn();
$repo = new \Pratyangi\Orders\OrderRepo($pdo, $clock);
$no = "PF-P15" . strtoupper(bin2hex(random_bytes(3)));
$oid = $repo->create(["orderNo" => $no, "customerId" => $custId, "key" => bin2hex(random_bytes(16)), "itemsTotalPaise" => 249900, "taxPaise" => 11900, "totalPaise" => 249900,
    "shipTo" => ["name" => "Test Buyer", "phone" => "9876543210", "house" => "1-2-3", "street" => "Madhapur Main Road", "city" => "Hyderabad", "state" => "Telangana", "pincode" => "500081"],
    "items" => [["sku" => "IT SAR 2/B", "name" => "Test saree", "quantity" => 1, "unitPricePaise" => 249900, "taxPaise" => 11900]]])["order"]->id;
$rz = "order_p15" . bin2hex(random_bytes(4)); $repo->setRazorpayOrder($oid, $rz, "test"); $repo->markPaid($oid, $rz, "pay_p15" . bin2hex(random_bytes(4)), 249900);
$repo->saveTracking($oid, "shipped", "TESTAWB12345", "Test Courier", (float) time());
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
    foreach ([["hamburger-accessories-390", "/", 390, 1100, $open], ["orders-shipped-390", "/account/orders", 390, 1100, ""], ["order-detail-390", "/account/orders/" . $no, 390, 1600, ""]] as [$name, $path, $w, $h, $js]) {
        $wrap($path, $w, $h, $js);
        echo ($shoot("$out/$name.png", $w, $h, 8296) ? "saved " : "MISSING ") . $name . "
";
    }
} finally {
    BrowserRig::stop($server);
}
