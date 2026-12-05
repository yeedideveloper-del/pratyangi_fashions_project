<?php
declare(strict_types=1);

// EP4f: Request a return through the App with a fake ERP: My Orders button/status/help per ERP state, the return page, order number + phone
// sent = the shop order's own, CSRF (Origin) refusal, 5 requests per customer per hour, fixed friendly texts (never the ERP's own words or a code).
// NEEDS MySQL 3399 (*_test): tools\run_db.ps1 -Only db_return_ui_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';

use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Orders\ReturnService;
use Pratyangi\Security\Tokens;
use Pratyangi\Support\Logger;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_return_ui_test');
$erp = new FakeErp();
try {
    $erp->start();
    $now = (float) time();
    $mailer = new class implements \Pratyangi\Mail\Mailer {
        public function isAvailable(): bool { return true; }
        public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void {}
    };
    $logger = new Logger('error', static function (string $l): void {});
    $app = static fn (float $at): App => new App(Helpers::config(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500', 'CHECKOUT_ENABLED' => 'true', 'PAYMENTS_ENABLED' => 'true', 'SMS_ENABLED' => 'false', 'RAZORPAY_KEY_ID' => 'rzp_test_FakeKeyId123', 'RAZORPAY_KEY_SECRET' => 'fake-razorpay-secret-for-tests-only', 'RAZORPAY_WEBHOOK_SECRET' => 'fake-webhook-secret-for-tests-only-0123', 'SHOP_SUPPORT_EMAIL' => 'info@example.com']),
        $logger, new FixedClock($at), static fn (): \PDO => $pdo, $mailer, new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY), new DbRateLimitStore(static fn (): \PDO => $pdo));
    $pdo->prepare('INSERT INTO shop_customers (name, email, mobile, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3))')->execute(['Return Buyer', 'ret@example.com', '+919800000141']);
    $cust = (int) $pdo->lastInsertId();
    $token = Tokens::newToken();
    (new SessionRepo($pdo))->create($cust, Tokens::sha256($token), $now + 86400, 'TestAgent');
    $repo = new \Pratyangi\Orders\OrderRepo($pdo, new FixedClock($now));
    $no = 'PF-RET' . strtoupper(bin2hex(random_bytes(3)));
    $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 100000, 'taxPaise' => 4762, 'totalPaise' => 100000,
        'shipTo' => ['name' => 'Return Buyer', 'phone' => '9876543210', 'house' => '1', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
        'items' => [['sku' => 'T-1', 'name' => 'Test saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 4762]]])['order']->id;
    $repo->setRazorpayOrder($id, 'order_ret1', 'test');
    $repo->markPaid($id, 'order_ret1', 'pay_ret1', 100000);
    $delivered = (new DateTimeImmutable('@' . (int) $now))->setTimezone(new DateTimeZone('Asia/Kolkata'))->modify('-1 day')->format(DATE_ATOM);
    file_put_contents($erp->dir . '/track.json', json_encode(['status_label' => 'Delivered', 'awb' => 'RET123', 'courier' => 'Test Courier', 'tracking_url' => '', 'history' => [['status' => 'Shipped', 'at' => $delivered], ['status' => 'Delivered', 'at' => $delivered]]]));
    $cookie = ['Cookie' => 'pf_session=' . $token];
    $get = static fn (App $a, string $path): string => $a->handle(Helpers::request('GET', $path, $cookie))->body();
    $status = static fn (bool $can, array $returns = [], bool $inReturn = false): int => (int) file_put_contents($erp->dir . '/return_status.json', json_encode(['status' => 200, 'body' => ['ok' => true, 'can_request' => $can, 'message' => null, 'delivered_at' => null,
        'items' => [['id' => 41, 'sku' => 'T-1', 'name' => 'Test saree', 'quantity' => '1', 'in_return' => $inReturn]], 'returns' => $returns]]));
    $create = static fn (int $s, array $b): int => (int) file_put_contents($erp->dir . '/return_create.json', json_encode(['status' => $s, 'body' => $b]));
    $post = static fn (App $a, array $h = ['Origin' => Helpers::ORIGIN]) => $a->handle(Helpers::request('POST', '/api/v1/orders/' . $no . '/returns', $h + $cookie, ['itemIds' => [41], 'reason' => 'damaged', 'note' => 'torn pallu', 'photosOnWhatsapp' => true]));
    $sent = static function () use ($erp): array { $r = array_values(array_filter($erp->requests(), fn ($q) => $q['path'] === '/api/return_create.php')); return $r === [] ? [] : json_decode((string) end($r)['body'], true); };

    $t->test('My Orders: eligible = "Request return" button', function () use ($t, $status, $get, $app, $now, $no): void {
        $status(true);
        $html = $get($app($now), '/account/orders');
        $t->contains('href="/account/orders/' . $no . '/return">Request return</a>', $html);
    });
    $t->test('My Orders: open return = its status, no button', function () use ($t, $status, $get, $app, $now): void {
        $status(false, [['return_no' => 'RET-X-1', 'reason' => 'DAMAGED', 'status' => 'APPROVED', 'created_at' => '2026-11-22 10:00:00']], true);
        $html = $get($app($now), '/account/orders');
        $t->contains('Return approved (RET-X-1)', $html);
        $t->ok(!str_contains($html, '>Request return</a>'), 'no button');
    });
    $t->test('My Orders: ERP says no (no delivered date / window over) = WhatsApp help line, no button', function () use ($t, $status, $get, $app, $now): void {
        $status(false);
        $html = $get($app($now), '/account/orders');
        $t->contains('Need help? Contact us on WhatsApp', $html);
        $t->ok(!str_contains($html, '>Request return</a>'), 'no button');
    });
    $t->test('return page: form with ERP item ids, reasons, note, WhatsApp box; phone-width page (viewport)', function () use ($t, $status, $get, $app, $now, $no): void {
        $status(true);
        $html = $get($app($now), '/account/orders/' . $no . '/return');
        foreach (['data-pf="return-form"', 'value="41"', 'value="DAMAGED"', 'value="DEFECTIVE"', 'value="WRONG_ITEM"', 'maxlength="500"', 'I will send 1–4 photos + order no. on WhatsApp', 'returns.js', 'name="viewport"'] as $needle) {
            $t->contains($needle, $html);
        }
        $t->ok(!str_contains($html, 'type="tel"'), 'no phone field');
    });
    $t->test('CSRF: no Origin or a foreign Origin = 403, nothing sent to the ERP', function () use ($t, $post, $app, $now, $sent): void {
        $t->same(403, $post($app($now), [])->status());
        $t->same(403, $post($app($now), ['Origin' => 'https://evil.example'])->status());
        $t->same([], $sent());
    });
    $t->test('created: 201 + order no and phone are the shop order\'s own (= what createOrder sent as order_no)', function () use ($t, $post, $create, $app, $now, $sent, $no): void {
        $create(201, ['ok' => true, 'return_no' => 'RET-' . $no . '-1', 'status' => 'REQUESTED']);
        $r = $post($app($now));
        $t->same(201, $r->status());
        $t->same(['returnNo' => 'RET-' . $no . '-1', 'status' => 'REQUESTED'], json_decode($r->body(), true));
        $t->same([$no, '9876543210'], [$sent()['order_no'], $sent()['phone']]);
    });
    $t->test('after submit: the page shows the return no + next steps', function () use ($t, $status, $get, $app, $now, $no): void {
        $status(false, [['return_no' => 'RET-' . $no . '-1', 'reason' => 'DAMAGED', 'status' => 'REQUESTED', 'created_at' => '2026-11-22 10:00:00']], true);
        $html = $get($app($now), '/account/orders/' . $no . '/return');
        foreach (['Return requested', 'Return no. RET-' . $no . '-1', 'Send 1 to 4 photos', 'Wait for our approval', 'ship the item back to us yourself', 'up to ₹100'] as $needle) {
            $t->contains($needle, $html);
        }
    });
    $t->test('friendly texts: ERP words and codes never reach the customer', function () use ($t, $post, $create, $app, $now): void {
        $at = $now + 7200; // a fresh hour for the limiter
        foreach ([[422, 'The 7-day return window for this order has ended.', 409, ReturnService::MSG_WINDOW], [422, 'Please contact us on WhatsApp for this order.', 409, ReturnService::MSG_HELP],
            [409, 'An item already has an open return.', 409, ReturnService::MSG_OPEN], [422, 'SQLSTATE[23000] something odd', 409, ReturnService::MSG_FAILED], [500, 'boom', 503, ReturnService::MSG_FAILED]] as [$code, $erpMsg, $want, $text]) {
            $create($code, ['ok' => false, 'error' => $erpMsg]);
            $r = $post($app($at));
            $t->same([$want, $text], [$r->status(), json_decode($r->body(), true)['message'] ?? null], $erpMsg);
            $t->ok(!str_contains($r->body(), 'SQLSTATE') && !str_contains($r->body(), 'HTTP'), 'no raw text');
        }
    });
    $t->test('photos box not ticked = 422 before the ERP', function () use ($t, $app, $now, $no, $cookie): void {
        $r = $app($now + 14400)->handle(Helpers::request('POST', '/api/v1/orders/' . $no . '/returns', ['Origin' => Helpers::ORIGIN] + $cookie, ['itemIds' => [41], 'reason' => 'damaged']));
        $t->same(422, $r->status());
    });
    $t->test('rate limit: 5 per customer per hour, the 6th = 429 with a friendly text', function () use ($t, $post, $create, $app, $now): void {
        $create(201, ['ok' => true, 'return_no' => 'RET-L', 'status' => 'REQUESTED']);
        $at = $now + 36000;
        $codes = [];
        for ($i = 0; $i < 6; $i++) {
            $codes[] = $post($app($at))->status();
        }
        $t->same([201, 201, 201, 201, 201, 429], $codes);
        $t->same(201, $post($app($at + 3601))->status(), 'next hour open again');
    });
    $t->test('another customer\'s order number = 404', function () use ($t, $app, $now, $cookie): void {
        $r = $app($now + 50000)->handle(Helpers::request('POST', '/api/v1/orders/PF-NOTMINE/returns', ['Origin' => Helpers::ORIGIN] + $cookie, ['itemIds' => [41], 'reason' => 'damaged', 'photosOnWhatsapp' => true]));
        $t->same(404, $r->status());
    });
} finally {
    $erp->stop();
}
exit($t->finish());
