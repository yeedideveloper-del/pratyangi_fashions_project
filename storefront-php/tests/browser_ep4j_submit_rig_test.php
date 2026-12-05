<?php
declare(strict_types=1);

// EP4j: keeps the shop (localhost:3000, the test ORIGIN) + fake ERP up so a person or the browser pane can do a REAL Submit of the return form.
// Stops after 10 minutes or when .tmp/ep4j_stop exists. Once the fake ERP sees return_create, its status answer shows the open return.
// Run: tools\run_db.ps1 -Only browser_ep4j_submit_rig_test   (then open http://localhost:3000/account/orders/PF-RIG1/return)
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';
require __DIR__ . '/lib/FakeErp.php';

use Pratyangi\Auth\SessionRepo;
use Pratyangi\Security\Tokens;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$erp = new FakeErp();
$erp->start();
$now = (float) time();
$pdo->prepare('INSERT INTO shop_customers (name, email, mobile, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3))')->execute(['Priya Reddy', 'priya@example.com', '+919800000151']);
$cust = (int) $pdo->lastInsertId();
$token = Tokens::newToken();
(new SessionRepo($pdo))->create($cust, Tokens::sha256($token), $now + 86400, 'Rig');
$repo = new \Pratyangi\Orders\OrderRepo($pdo, new FixedClock($now));
$no = 'PF-RIG1';
$id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 450000, 'taxPaise' => 21429, 'totalPaise' => 450000,
    'shipTo' => ['name' => 'Priya Reddy', 'phone' => '9876543210', 'house' => '2-14', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
    'items' => [['sku' => 'T-1', 'name' => 'Kanchipuram silk saree', 'quantity' => 1, 'unitPricePaise' => 250000, 'taxPaise' => 11905], ['sku' => 'T-2', 'name' => 'Pochampally ikat saree', 'quantity' => 1, 'unitPricePaise' => 200000, 'taxPaise' => 9524]]])['order']->id;
$repo->setRazorpayOrder($id, 'order_rig1', 'test');
$repo->markPaid($id, 'order_rig1', 'pay_rig1', 450000);
$at = (new DateTimeImmutable('-1 day', new DateTimeZone('Asia/Kolkata')))->format(DATE_ATOM);
file_put_contents($erp->dir . '/track.json', json_encode(['status_label' => 'Delivered', 'awb' => 'RIG1', 'courier' => 'Xpressbees', 'tracking_url' => '', 'history' => [['status' => 'Delivered', 'at' => $at]]]));
$items = [['id' => 41, 'sku' => 'T-1', 'name' => 'Kanchipuram silk saree', 'quantity' => '1', 'in_return' => false], ['id' => 42, 'sku' => 'T-2', 'name' => 'Pochampally ikat saree', 'quantity' => '1', 'in_return' => false]];
$status = static fn (array $body): int => (int) file_put_contents($erp->dir . '/return_status.json', json_encode(['status' => 200, 'body' => ['ok' => true, 'message' => null, 'delivered_at' => null] + $body]));
$status(['can_request' => true, 'items' => $items, 'returns' => []]);
file_put_contents($erp->dir . '/return_create.json', json_encode(['status' => 201, 'body' => ['ok' => true, 'return_no' => 'RET-' . $no . '-1', 'status' => 'REQUESTED']]));
$tmp = Tmp::dir('pf_ep4jr_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 3000, ['PF_CC_SMS' => 'false', 'PF_CC_FWD' => '1', 'PF_CC_ALL' => '1', 'PF_CC_COOKIE' => $token, 'PF_CC_ERP_URL' => rtrim($erp->baseUrl(), '/'), 'PF_CC_ERP_KEY' => FakeErp::KEY, 'PF_CC_ERP_OKEY' => FakeErp::ORDER_KEY]);
$stop = (getenv('PF_TMP_DIR') ?: dirname(__DIR__, 3) . '/.tmp') . '/ep4j_stop';
@unlink($stop);
echo "RIG UP: http://localhost:3000/account/orders/$no/return\n";
$sent = null;
try {
    for ($end = time() + 600; time() < $end && !is_file($stop); usleep(300000)) {
        if ($sent === null) {
            foreach ($erp->requests() as $r) {
                if (str_contains((string) ($r['path'] ?? json_encode($r)), 'return_create')) {
                    $sent = $r;
                    $status(['can_request' => true, 'items' => [['in_return' => true] + $items[0], $items[1]], 'returns' => [['return_no' => 'RET-' . $no . '-1', 'reason' => 'DAMAGED', 'status' => 'REQUESTED', 'created_at' => date('Y-m-d H:i:s')]]]);
                    echo 'SUBMIT REACHED FAKE ERP: ' . json_encode($r) . "\n";
                }
            }
        }
    }
} finally {
    @unlink($stop);
    BrowserRig::stop($server);
    $erp->stop();
}
echo $sent !== null ? "PASS submit reached the ERP\n" : "NO SUBMIT SEEN\n";
exit($sent !== null ? 0 : 1);
