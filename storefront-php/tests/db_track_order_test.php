<?php
declare(strict_types=1);

// p16 A7: App::trackOrder through My Orders with a fake ERP: status read + saved, 60 s cache (no 2nd ERP call), ERP down -> last known status,
// each step its own date, Shipped / Out for delivery mail once. NEEDS MySQL 3399 (*_test): tools\run_db.ps1 -Only db_track_order_test.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';

use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Security\Tokens;
use Pratyangi\Support\Logger;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_track_order_test');
$erp = new FakeErp();
try {
    $erp->start();
    $now = (float) time();
    $clock = new FixedClock($now);
    $sent = [];
    $mailer = new class ($sent) implements \Pratyangi\Mail\Mailer {
        public function __construct(private array &$sent) {}
        public function isAvailable(): bool { return true; }
        public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void { $this->sent[] = $subject; }
    };
    $logger = new Logger('error', static function (string $l): void {});
    $app = static fn (FixedClock $c): App => new App(Helpers::config(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500', 'CHECKOUT_ENABLED' => 'true', 'PAYMENTS_ENABLED' => 'true', 'SMS_ENABLED' => 'false', 'RAZORPAY_KEY_ID' => 'rzp_test_FakeKeyId123', 'RAZORPAY_KEY_SECRET' => 'fake-razorpay-secret-for-tests-only', 'RAZORPAY_WEBHOOK_SECRET' => 'fake-webhook-secret-for-tests-only-0123', 'SHOP_SUPPORT_EMAIL' => 'info@example.com']),
        $logger, $c, static fn (): \PDO => $pdo, $mailer, new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY), new DbRateLimitStore(static fn (): \PDO => $pdo));
    $pdo->prepare('INSERT INTO shop_customers (name, email, mobile, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3))')->execute(['Track Buyer', 'track@example.com', '+919800000131']);
    $cust = (int) $pdo->lastInsertId();
    $token = Tokens::newToken();
    (new SessionRepo($pdo))->create($cust, Tokens::sha256($token), $now + 86400, 'TestAgent');
    $repo = new \Pratyangi\Orders\OrderRepo($pdo, $clock);
    $no = 'PF-TRK' . strtoupper(bin2hex(random_bytes(3)));
    $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 100000, 'taxPaise' => 4762, 'totalPaise' => 100000,
        'shipTo' => ['name' => 'Track Buyer', 'phone' => '9876543210', 'house' => '1', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
        'items' => [['sku' => 'T-1', 'name' => 'Test saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 4762]]])['order']->id;
    $repo->setRazorpayOrder($id, 'order_trk1', 'test');
    $repo->markPaid($id, 'order_trk1', 'pay_trk1', 100000);
    $page = static fn (App $a): string => $a->handle(Helpers::request('GET', '/account/orders/' . $no, ['Cookie' => 'pf_session=' . $token]))->body();
    $calls = static fn (): int => count(array_filter($erp->requests(), static fn (array $r): bool => $r['path'] === '/api/order_track.php'));
    $row = static fn (): array => $pdo->query('SELECT shipment_status, awb, courier, shipment_events FROM shop_orders WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
    $track = static fn (string $label, array $hist): int => (int) file_put_contents($erp->dir . '/track.json', json_encode(['status_label' => $label, 'awb' => 'TRK12345', 'courier' => 'Test Courier', 'tracking_url' => 'https://shiprocket.co/tracking/TRK12345', 'history' => $hist]));

    $t->test('status read from the ERP and saved (Shipped, AWB, courier, step dates)', function () use ($t, $track, $page, $app, $clock, $row, $calls): void {
        $track('Shipped', [['status' => 'Placed', 'at' => '2026-11-10T10:00:00+05:30'], ['status' => 'Packed', 'at' => '2026-11-11T10:00:00+05:30'], ['status' => 'Shipped', 'at' => '2026-11-12T10:00:00+05:30']]);
        $html = $page($app($clock));
        $r = $row();
        $t->same(['shipped', 'TRK12345', 'Test Courier'], [$r['shipment_status'], $r['awb'], $r['courier']], 'saved');
        $t->same(['packed', 'shipped'], array_keys(json_decode((string) $r['shipment_events'], true)), 'step dates saved');
        $t->ok(str_contains($html, '11 Nov 2026') && str_contains($html, '12 Nov 2026'), 'each step shows its own date');
        $t->ok(str_contains($html, 'https://shiprocket.co/tracking/TRK12345'), 'track link');
        $t->ok(!str_contains($html, 'Shipping updates will appear here.'), 'note hidden once shipped');
        $t->same(1, $calls(), 'one ERP call');
    });
    $t->test('cache 60 s: a second view within a minute does not ask the ERP', function () use ($t, $page, $app, $clock, $calls): void {
        $page($app($clock));
        $t->same(1, $calls(), 'still one ERP call');
    });
    $t->test('ERP down -> the last known status stays', function () use ($t, $erp, $page, $app, $now, $row, $calls): void {
        $erp->flag('fail');
        $html = $page($app(new FixedClock($now + 61)));
        $t->same(2, $calls(), 'asked again after 60 s');
        $t->same('shipped', $row()['shipment_status'], 'last known status kept');
        $t->ok(str_contains($html, 'Shipped'), 'page still shows Shipped');
        $erp->flag('fail', false);
    });
    $t->test('Out for delivery: saved, mail once', function () use ($t, $track, $page, $app, $now, $row, &$sent): void {
        $track('Out for delivery', [['status' => 'Shipped', 'at' => '2026-11-12T10:00:00+05:30'], ['status' => 'Out for delivery', 'at' => '2026-11-13T09:00:00+05:30']]);
        $page($app(new FixedClock($now + 200)));
        $page($app(new FixedClock($now + 400)));
        $t->same('out', $row()['shipment_status'], 'out saved');
        $t->same(1, count(array_filter($sent, static fn (string $s): bool => str_contains($s, 'out for delivery'))), 'out-for-delivery mail once');
        $t->same(1, count(array_filter($sent, static fn (string $s): bool => str_contains($s, 'has shipped'))), 'shipped mail once');
    });
} finally {
    $erp->stop();
}
exit($t->finish());
