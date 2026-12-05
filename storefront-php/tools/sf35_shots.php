<?php
declare(strict_types=1);

// NEEDS MySQL (throwaway test database) and Chrome. Run: tools\run_db.ps1 -Only ..\tools\sf35_shots
// SF35 screenshots at 390 (REVIEWS_ENABLED on): My Reviews, review edit, update profile photo dialog, order review, notifications, membership -> .tmp\sf35\*.png
require dirname(__DIR__) . '/tests/lib/TestCase.php';
require dirname(__DIR__) . '/tests/lib/Helpers.php';
require dirname(__DIR__) . '/tests/lib/DbGuard.php';
require dirname(__DIR__) . '/tests/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
$pdo = DbGuard::connect();
$pdo->exec((string) file_get_contents(dirname(__DIR__) . '/sql/014_reviews.sql'));
$out = dirname(__DIR__, 3) . '/.tmp/sf35';
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    exit("cannot create the output folder\n");
}
$tmp = Tmp::dir('pf_sf35_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Asha Rao', 'email' => 'sf35' . bin2hex(random_bytes(3)) . '@example.com', 'mobile' => '98' . random_int(10000000, 99999999), 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? $m[1] : '';
$cid = (int) $pdo->query("SELECT id FROM shop_customers WHERE name = 'Asha Rao' ORDER BY id DESC LIMIT 1")->fetchColumn();
// one address, one delivered order with two sarees (one reviewed, one waiting)
$pdo->prepare('INSERT INTO shop_customer_addresses (customer_id, recipient_name, phone, house, street, city, state, pincode, is_default) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)')
    ->execute([$cid, 'Asha Rao', '9876543210', '50-1-16', 'Seethammadhara Main Road', 'Visakhapatnam', 'Andhra Pradesh', '530013']);
$pdo->prepare("INSERT INTO shop_orders (order_no, customer_id, idempotency_key, status, items_total_paise, tax_paise, total_paise, ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode, shipment_status)
    VALUES (?, ?, 'k-sf35', 'PLACED', 3000000, 0, 3000000, 'Asha Rao', '9876543210', '50-1-16', 'Seethammadhara', 'Visakhapatnam', 'Andhra Pradesh', '530013', 'delivered')")->execute(['PFSF35' . random_int(100, 999), $cid]);
$orderId = (int) $pdo->lastInsertId();
$item = $pdo->prepare("INSERT INTO shop_order_items (order_id, sku, name, quantity, unit_price_paise) VALUES (?, ?, ?, 1, 1500000)");
$item->execute([$orderId, 'SKU-SF35-1', 'Kanchipuram Silk Saree']);
$reviewed = (int) $pdo->lastInsertId();
$item->execute([$orderId, 'SKU-SF35-2', 'Banarasi Georgette Saree']);
$pdo->prepare("INSERT INTO shop_reviews (order_item_id, sku, customer_id, stars, text, status) VALUES (?, 'SKU-SF35-1', ?, 4, 'Soft silk and the colour is just like the photos.', 'pending')")->execute([$reviewed, $cid]);

$shots = [
    'my-reviews' => ['/account/reviews', ''],
    'review-edit' => ['/account/reviews/edit?item=' . $reviewed, ''],
    'profile-photo' => ['/account?view=profile', 'var o=d.querySelector("[data-pf=photo-open]");if(o)o.click();'],
    'order-review' => ['/checkout/review', ''],
    'notifications' => ['/account/notifications', ''],
    'membership' => ['/account/membership', ''],
];
$server = BrowserRig::serve($router, 3000, ['PF_CC_REVIEWS' => 'true', 'PF_CC_FWD' => '1', 'PF_CC_HITLOG' => $out . '/hits.log']);
$n = 0;
try {
    foreach ($shots as $name => [$path, $js]) {
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:390px;height:1400px;border:0;display:block"></iframe><script>document.cookie="pf_session=' . $cookie . '; path=/";var f=document.getElementById("f");f.onload=function(){setTimeout(function(){var d=f.contentDocument;var a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $js . '},800);};f.src=' . json_encode($path) . ';</script></body>');
        $file = $out . '/' . $name . '-390.png';
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=6000', '--window-size=390,1400', '--screenshot=' . $file, 'http://localhost:3000/__w'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        Tmp::track($p);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        Tmp::kill($p);
        $n += is_file($file) ? 1 : 0;
        echo (is_file($file) ? '' : 'MISSING ') . $file . "\n";
    }
} finally {
    BrowserRig::stop($server);
    DbGuard::clean($pdo);
}
echo 'PASS ' . $n . ' / FAIL ' . (count($shots) - $n) . "\n";
