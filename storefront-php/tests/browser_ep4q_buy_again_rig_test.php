<?php
declare(strict_types=1);

// EP4q: keeps the shop (localhost:3000) + fake ERP up with one CANCELLED 2-item order, so the browser pane can click My Orders > Buy Again.
// Stops after 10 minutes or when .tmp/ep4q_stop exists.
// Run: tools/run_db.ps1 -Only browser_ep4q_buy_again_rig_test, then open http://localhost:3000/account/orders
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
$delivered = getenv('PF_EP4Q_DELIVERED') === '1'; // DELIVERED order: FAKE-1 still sold, T-2 gone
$no = 'PF-RIG1';
$id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 450000, 'taxPaise' => 21429, 'totalPaise' => 450000,
    'shipTo' => ['name' => 'Priya Reddy', 'phone' => '9876543210', 'house' => '2-14', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
    'items' => [['sku' => $delivered ? 'FAKE-1' : 'T-1', 'name' => 'Kanchipuram silk saree', 'quantity' => 1, 'unitPricePaise' => 250000, 'taxPaise' => 11905], ['sku' => 'T-2', 'name' => 'Pochampally ikat saree', 'quantity' => 1, 'unitPricePaise' => 200000, 'taxPaise' => 9524]]])['order']->id;
$repo->setRazorpayOrder($id, 'order_rig1', 'test');
$repo->markPaid($id, 'order_rig1', 'pay_rig1', 450000);
$pdo->prepare("UPDATE shop_orders SET shipment_status = ? WHERE id = ?")->execute([$delivered ? 'delivered' : 'cancelled', $id]); if ($delivered) touch($erp->dir . '/stock_ok.flag'); // EP4q: Buy Again on a cancelled order
$tmp = Tmp::dir('pf_ep4q_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 3000, ['PF_CC_SMS' => 'false', 'PF_CC_FWD' => '1', 'PF_CC_ALL' => '1', 'PF_CC_COOKIE' => $token, 'PF_CC_ERP_URL' => rtrim($erp->baseUrl(), '/'), 'PF_CC_ERP_KEY' => FakeErp::KEY, 'PF_CC_ERP_OKEY' => FakeErp::ORDER_KEY]);
$stop = (getenv('PF_TMP_DIR') ?: dirname(__DIR__, 3) . '/.tmp') . '/ep4q_stop';
@unlink($stop);
echo "RIG UP: http://localhost:3000/account/orders\n";
try { for ($end = time() + 600; time() < $end && !is_file($stop); usleep(300000)); } finally { @unlink($stop); BrowserRig::stop($server); $erp->stop(); }
echo "RIG DOWN\n";
