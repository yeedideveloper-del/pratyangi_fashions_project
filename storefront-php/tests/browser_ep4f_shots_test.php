<?php
declare(strict_types=1);

// EP4f: screenshots of My Orders (Request return button) and the return page (form + after submit) at 320 / 390 / 1440, with the
// local fake ERP (no real ERP). Not pass/fail. Run: tools\run_db.ps1 -Only browser_ep4f_shots_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';
require __DIR__ . '/lib/FakeErp.php';

use Pratyangi\Auth\SessionRepo;
use Pratyangi\Security\Tokens;

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$out = dirname(__DIR__) . '/.claude/snapshots/2026-11-22-ep4f-return-ui/shots';
is_dir($out) || mkdir($out, 0775, true);
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$erp = new FakeErp();
$erp->start();
$now = (float) time();
$pdo->prepare('INSERT INTO shop_customers (name, email, mobile, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3))')->execute(['Priya Reddy', 'priya@example.com', '+919800000151']);
$cust = (int) $pdo->lastInsertId();
$token = Tokens::newToken();
(new SessionRepo($pdo))->create($cust, Tokens::sha256($token), $now + 86400, 'Shots');
$repo = new \Pratyangi\Orders\OrderRepo($pdo, new FixedClock($now));
$no = 'PF-RETSHOT1';
$id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 450000, 'taxPaise' => 21429, 'totalPaise' => 450000,
    'shipTo' => ['name' => 'Priya Reddy', 'phone' => '9876543210', 'house' => '2-14', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
    'items' => [['sku' => 'T-1', 'name' => 'Kanchipuram silk saree', 'quantity' => 1, 'unitPricePaise' => 250000, 'taxPaise' => 11905], ['sku' => 'T-2', 'name' => 'Pochampally ikat saree', 'quantity' => 1, 'unitPricePaise' => 200000, 'taxPaise' => 9524]]])['order']->id;
$repo->setRazorpayOrder($id, 'order_shot1', 'test');
$repo->markPaid($id, 'order_shot1', 'pay_shot1', 450000);
$at = (new DateTimeImmutable('-1 day', new DateTimeZone('Asia/Kolkata')))->format(DATE_ATOM);
file_put_contents($erp->dir . '/track.json', json_encode(['status_label' => 'Delivered', 'awb' => 'SHOT1', 'courier' => 'Xpressbees', 'tracking_url' => '', 'history' => [['status' => 'Shipped', 'at' => $at], ['status' => 'Delivered', 'at' => $at]]]));
$items = [['id' => 41, 'sku' => 'T-1', 'name' => 'Kanchipuram silk saree', 'quantity' => '1', 'in_return' => false], ['id' => 42, 'sku' => 'T-2', 'name' => 'Pochampally ikat saree', 'quantity' => '1', 'in_return' => false]];
$status = static fn (array $body): int => (int) file_put_contents($erp->dir . '/return_status.json', json_encode(['status' => 200, 'body' => ['ok' => true, 'message' => null, 'delivered_at' => null] + $body]));
$tmp = Tmp::dir('pf_ep4fs_');
$router = BrowserRig::router($tmp);
$server = BrowserRig::serve($router, 8297, ['PF_CC_SMS' => 'false', 'PF_CC_ALL' => '1', 'PF_CC_COOKIE' => $token, 'PF_CC_ERP_URL' => rtrim($erp->baseUrl(), '/'), 'PF_CC_ERP_KEY' => FakeErp::KEY, 'PF_CC_ERP_OKEY' => FakeErp::ORDER_KEY]);
$shot = static function (string $path, int $w, int $h, string $name) use ($chrome, $tmp, $out): void {
    file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0\"><iframe src=\"$path\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe>");
    $file = "$out/$name-$w.png";
    $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=8000', '--window-size=' . max($w, 600) . ',' . $h,
        '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8297/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
    $p === false ?: proc_close($p);
    echo (is_file($file) ? 'saved ' : 'MISSING ') . basename($file) . "\n";
};
try {
    $status(['can_request' => true, 'items' => $items, 'returns' => []]);
    foreach ([[1440, 1500], [390, 1900], [320, 2000]] as [$w, $h]) {
        $shot('/account/orders', $w, $h, 'orders');
        $shot('/account/orders/' . $no . '/return', $w, $h, 'return-form');
    }
    $status(['can_request' => true, 'items' => [['in_return' => true] + $items[0], $items[1]], 'returns' => [['return_no' => 'RET-' . $no . '-1', 'reason' => 'DAMAGED', 'status' => 'REQUESTED', 'created_at' => '2026-11-22 10:00:00']]]);
    foreach ([[1440, 1300], [390, 1700]] as [$w, $h]) {
        $shot('/account/orders/' . $no . '/return', $w, $h, 'return-form-one-open');
    }
    $items[1]['in_return'] = true;
    $status(['can_request' => true, 'items' => [['in_return' => true] + $items[0], $items[1]], 'returns' => [['return_no' => 'RET-' . $no . '-1', 'reason' => 'DAMAGED', 'status' => 'REQUESTED', 'created_at' => '2026-11-22 10:00:00']]]);
    foreach ([[1440, 1300], [390, 1700], [320, 1800]] as [$w, $h]) {
        $shot('/account/orders/' . $no . '/return', $w, $h, 'return-done');
        $shot('/account/orders', $w, $h, 'orders-open');
    }
} finally {
    BrowserRig::stop($server);
    $erp->stop();
}
