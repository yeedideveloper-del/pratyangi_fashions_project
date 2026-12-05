<?php
declare(strict_types=1);

// p28: a fully refunded order releases the ERP's reserved stock (ErpClient::cancelOrder through PaymentService::webhook + the recovery job).
// NEEDS MySQL: the throwaway database on 3399 (*_test), via tools\run_db.ps1 -Only db_erp_cancel_test. Fake ERP over HTTP; no real Razorpay, ERP or mail.
// There is no storefront cancel or admin cancel path (orders are paid before they reach the ERP); the Razorpay refund webhook is the only trigger.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';
require __DIR__ . '/lib/FakeRazorpay.php';

use Pratyangi\App;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Payments\PaymentService;
use Pratyangi\Support\Logger;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_erp_cancel_test');
$erp = new FakeErp();
try {
    $erp->start();
    $logged = [];
    $logger = new Logger('debug', static function (string $line) use (&$logged): void { $logged[] = $line; });
    $sent = [];
    $mailer = new class ($sent) implements \Pratyangi\Mail\Mailer {
        public function __construct(private array &$sent) {}
        public function isAvailable(): bool { return true; }
        public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void { $this->sent[] = [$to, $subject, $text]; }
    };
    $settings = ['ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500',
        'PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_FakeKeyId123', 'RAZORPAY_KEY_SECRET' => 'fake-razorpay-secret-for-tests-only',
        'RAZORPAY_WEBHOOK_SECRET' => 'fake-webhook-secret-for-tests-only-0123', 'SHOP_SUPPORT_EMAIL' => 'info@example.com'];
    $app = new App(Helpers::config($settings), $logger, new FixedClock((float) time()), static fn (): \PDO => $pdo, $mailer,
        new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY),
        new DbRateLimitStore(static fn (): \PDO => $pdo), [], null, null, new FakeRazorpay());
    $svc = $app->paymentService();

    $pdo->prepare('INSERT INTO shop_customers (name, email, created_at, updated_at) VALUES (?, ?, NOW(3), NOW(3))')->execute(['Buyer', 'buyer.cancel@example.com']);
    $cust = (int) $pdo->lastInsertId();
    $n = 0;
    /** a PLACED order; $erpId null = the ERP never got it */
    $mk = static function (?int $erpId) use ($pdo, $cust, &$n): array {
        $n++;
        $no = 'PF-CANCEL-' . $n; $rzp = 'order_cancel' . $n;
        $pdo->prepare("INSERT INTO shop_orders (order_no, customer_id, idempotency_key, payment_method, status, items_total_paise, tax_paise, total_paise, ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode, erp_order_id, created_at)
            VALUES (?, ?, ?, 'RAZORPAY', 'PLACED', 100000, 0, 100000, 'A', '9876543210', '1', 'Road', 'Hyd', 'Telangana', '500001', ?, NOW(3))")->execute([$no, $cust, 'k' . $n, $erpId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO shop_razorpay_orders (order_id, razorpay_order_id, amount_paise, key_tag) VALUES (?, ?, 100000, 'test')")->execute([$id, $rzp]);
        return ['id' => $id, 'no' => $no, 'rzp' => $rzp];
    };
    $refund = static fn (string $rzp, int $refunded = 100000): array => ['event' => 'refund.processed', 'payload' => ['payment' => ['entity' => ['id' => 'pay_' . $rzp, 'order_id' => $rzp, 'amount' => 100000, 'amount_refunded' => $refunded, 'refund_status' => $refunded >= 100000 ? 'full' : 'partial']]]];
    $calls = static function () use ($erp): int { $f = $erp->dir . '/cancels.log'; return is_file($f) ? count(file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0; };
    $reset = static function () use ($erp, &$sent): void { @unlink($erp->dir . '/cancels.log'); $erp->flag('cancel_409', false); $erp->flag('cancel_down', false); $sent = []; };
    $state = static fn (int $id): array => $pdo->query("SELECT erp_cancel, erp_cancel_attempts FROM shop_orders WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    $alerts = static function () use (&$sent): array { return array_values(array_filter($sent, static fn (array $m): bool => str_contains($m[1], 'ERP needs a person'))); };

    $t->test('a full refund = exactly one ERP cancel call; a repeated webhook is safe (no second call)', function () use ($t, $svc, $mk, $refund, $calls, $reset, $state): void {
        $reset(); $o = $mk(77);
        $t->same('erp-done', $svc->webhook($refund($o['rzp'])));
        $t->same([1, 'DONE'], [$calls(), $state($o['id'])['erp_cancel']]);
        $t->same('refund-noted', $svc->webhook($refund($o['rzp'])), 'second delivery of the same event');
        $t->same(1, $calls(), 'still one call');
    });
    $t->test('a partial refund does not release the stock', function () use ($t, $svc, $mk, $refund, $calls, $reset, $state): void {
        $reset(); $o = $mk(78);
        $svc->webhook($refund($o['rzp'], 40000));
        $t->same([0, null], [$calls(), $state($o['id'])['erp_cancel']]);
    });
    $t->test('an order the ERP never got (no erp_order_id): no call', function () use ($t, $svc, $mk, $refund, $calls, $reset, $state): void {
        $reset(); $o = $mk(null);
        $t->same('refund-noted', $svc->webhook($refund($o['rzp'])));
        $t->same([0, null], [$calls(), $state($o['id'])['erp_cancel']]);
    });
    $t->test('ERP 409 (already packed): the refund stands, one staff alert with the agreed words, no second alert', function () use ($t, $svc, $mk, $refund, $calls, $reset, $state, $erp, $alerts, &$logged): void {
        $reset(); $erp->flag('cancel_409'); $o = $mk(79);
        $t->same('erp-manual', $svc->webhook($refund($o['rzp'])));
        $t->same(['MANUAL', 1], [$state($o['id'])['erp_cancel'], $calls()]);
        $a = $alerts();
        $t->same(1, count($a));
        $t->same(['info@example.com', true], [$a[0][0] ?? null, str_contains($a[0][2] ?? '', 'Order ' . $o['no'] . ' refunded but ERP order already packed: handle return manually.')]);
        $svc->webhook($refund($o['rzp']));
        $svc->recover();
        $t->same([1, 1], [count($alerts()), $calls()], 'repeat events and the recovery job do nothing more');
        $t->ok(str_contains(implode("\n", $logged), 'payment.erp_cancel_too_late'), 'a warn line is logged');
    });
    $t->test('ERP down: stays PENDING, the recovery job retries, then ONE staff alert after the maximum tries', function () use ($t, $svc, $mk, $refund, $calls, $reset, $state, $erp, $alerts): void {
        $reset(); $erp->flag('cancel_down'); $o = $mk(80);
        $t->same('erp-retry', $svc->webhook($refund($o['rzp'])));
        $t->same(['PENDING', 1], [$state($o['id'])['erp_cancel'], (int) $state($o['id'])['erp_cancel_attempts']]);
        for ($i = 2; $i < PaymentService::ERP_CANCEL_MAX_ATTEMPTS; $i++) {
            $svc->recover();
        }
        $t->same(['PENDING', 0], [$state($o['id'])['erp_cancel'], count($alerts())], 'one try short of the maximum: no alert yet');
        $svc->recover();
        $t->same(['MANUAL', 1, PaymentService::ERP_CANCEL_MAX_ATTEMPTS], [$state($o['id'])['erp_cancel'], count($alerts()), $calls()]);
        $svc->recover();
        $t->same([1, PaymentService::ERP_CANCEL_MAX_ATTEMPTS], [count($alerts()), $calls()], 'no more calls and no second alert');
    });
    $t->test('ERP down first, up later: the recovery job releases it (DONE), no alert', function () use ($t, $svc, $mk, $refund, $calls, $reset, $state, $erp, $alerts): void {
        $reset(); $erp->flag('cancel_down'); $o = $mk(81);
        $svc->webhook($refund($o['rzp']));
        $erp->flag('cancel_down', false);
        $counts = $svc->recover();
        $t->same(['DONE', 2, 0, 1], [$state($o['id'])['erp_cancel'], $calls(), count($alerts()), $counts['erp_cancel_done'] ?? 0]);
    });
    $t->test('no key or secret in the log lines', function () use ($t, &$logged): void {
        $t->ok(!str_contains(implode("\n", $logged), FakeErp::ORDER_KEY), 'order key never logged');
    });
} finally {
    $erp->stop();
}
exit($t->finish());
