<?php
declare(strict_types=1);

// EP4s: My Orders + order detail thumbnails with 2 different-ratio photos (landscape band.jpg, portrait journal-1.jpg swapped in
// after load), at 390 / 1366 / 1920; also checks no sideways page overflow. Run: tools\run_db.ps1 -Only browser_ep4s_thumbs_shots_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Auth\SessionRepo;
use Pratyangi\Security\Tokens;

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$out = dirname(__DIR__) . '/.claude/snapshots/2026-11-23-ep4s-order-thumbs/shots';
is_dir($out) || mkdir($out, 0775, true);
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$now = (float) time();
$pdo->prepare('INSERT INTO shop_customers (name, email, mobile, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3))')->execute(['Priya Reddy', 'priya@example.com', '+919800000152']);
$cust = (int) $pdo->lastInsertId();
$token = Tokens::newToken();
(new SessionRepo($pdo))->create($cust, Tokens::sha256($token), $now + 86400, 'Shots');
$repo = new \Pratyangi\Orders\OrderRepo($pdo, new FixedClock($now));
$ship = ['name' => 'Priya Reddy', 'phone' => '9876543210', 'house' => '2-14', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'];
foreach ([['PF-THUMB1', [['T-1', 'Kanchipuram silk saree'], ['T-2', 'Pochampally ikat saree']]], ['PF-THUMB2', [['T-3', 'Banarasi silk saree']]]] as $n => [$no, $lines]) {
    $items = array_map(static fn (array $l): array => ['sku' => $l[0], 'name' => $l[1], 'quantity' => 1, 'unitPricePaise' => 200000, 'taxPaise' => 9524, 'imagePath' => 'x/' . $l[0] . '.jpg'], $lines);
    $total = 200000 * count($items);
    $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => $total, 'taxPaise' => 9524 * count($items), 'totalPaise' => $total, 'shipTo' => $ship, 'items' => $items])['order']->id;
    $repo->setRazorpayOrder($id, 'order_th' . $n, 'test');
    $repo->markPaid($id, 'order_th' . $n, 'pay_th' . $n, $total);
}
$tmp = Tmp::dir('pf_ep4st_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 8296, ['PF_CC_SMS' => 'false', 'PF_CC_ALL' => '1', 'PF_CC_COOKIE' => $token]);
// After load: photo 1 = landscape, 2 = portrait, 3 = landscape; then mark sideways overflow in the title bar text.
$js = "var d=this.contentDocument,p=['/assets/images/about/journal-1.jpg','/assets/images/about/band.jpg'];d.querySelectorAll('.pf_ordThumb,.pf_ordImg').forEach(function(i,k){i.loading='eager';i.src=p[k%2]});"
    . "var o=d.documentElement.scrollWidth-d.documentElement.clientWidth;if(o>0){var b=d.createElement('p');b.textContent='OVERFLOW '+o+'px';b.style.cssText='position:fixed;top:0;left:0;background:red;color:#fff;z-index:9999';d.body.appendChild(b)}";
try {
    foreach ([[390, 1600], [1366, 1000], [1920, 1000]] as [$w, $h]) {
        foreach (['orders' => '/account/orders', 'detail' => '/account/orders/PF-THUMB1'] as $name => $path) {
            file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0\"><iframe src=\"$path\" onload=\"$js\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe>");
            $file = "$out/$name-$w.png";
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=8000', '--window-size=' . max($w, 600) . ',' . $h,
                '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
            $p === false ?: proc_close($p);
            echo (is_file($file) ? 'saved ' : 'MISSING ') . basename($file) . "\n";
        }
    }
} finally {
    BrowserRig::stop($server);
}
