<?php
declare(strict_types=1);

// SF4: Razorpay webhook, recovery job, order SMS once, failed SMS once per payment, ERP total mismatch, receipt email.
// NEEDS MySQL: the throwaway database on 3399 (*_test), via tools\run_db.ps1 -Only sf4_payments_test. Fake ERP (HTTP), fake Razorpay
// (in memory), fake SMS gateway (HTTP). No real Razorpay, ERP, SMS or mail.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';
require __DIR__ . '/lib/FakeRazorpay.php';
require __DIR__ . '/lib/FakeSms.php';

use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Http\Response;
use Pratyangi\Mail\NullMailer;
use Pratyangi\Payments\PaymentService;
use Pratyangi\Security\Tokens;
use Pratyangi\Sms\HttpSmsGateway;
use Pratyangi\Sms\SmsTemplates;
use Pratyangi\Support\Logger;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('sf4_payments_test');
$erp = new FakeErp();
$sms = new FakeSms();
try {
$erp->start();
$sms->start();
$erp->flag('stock_ok');

$secret = 'fake-razorpay-secret-for-tests-only';
$hookSecret = 'fake-webhook-secret-for-tests-only-0123';
$clock = new FixedClock((float) (intdiv(time(), 86400) * 86400 + 43200));
$logged = [];
$logger = new Logger('debug', static function (string $line) use (&$logged): void { $logged[] = $line; });
$rzp = new FakeRazorpay();
// a mailer that only counts (the order email is claimed once per order in shop_mail_events; NullMailer would skip it as unavailable)
$sent = [];
$mailer = new class ($sent) implements \Pratyangi\Mail\Mailer {
    public function __construct(private array &$sent) {}
    public function isAvailable(): bool { return true; }
    public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void { $this->sent[] = [$to, $subject]; }
};
$settings = [
    'ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500',
    'PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_FakeKeyId123', 'RAZORPAY_KEY_SECRET' => $secret,
    'RAZORPAY_WEBHOOK_SECRET' => $hookSecret, 'SMS_ENABLED' => 'true', 'SHOP_SUPPORT_EMAIL' => 'info@example.com',
];
$makeApp = static function (array $settings, ?array $limits = null) use ($pdo, $clock, $logger, $erp, $sms, $rzp, $mailer): App {
    return new App(Helpers::config($settings), $logger, $clock, static fn (): \PDO => $pdo, $mailer,
        new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY),
        new DbRateLimitStore(static fn (): \PDO => $pdo), $limits ?? ['payment_order' => 100000, 'payment_verify' => 100000, 'coupon' => 100000], null,
        new HttpSmsGateway($sms->url(), 'shop-user', FakeSms::KEY, 'PRTYFN', 3), $rzp);
};
$app = $makeApp($settings);

$ins = $pdo->prepare('INSERT INTO shop_customers (name, email, mobile, mobile_verified_at, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, NOW(3), ?, NOW(3), NOW(3))');
$ins->execute(['Buyer A', 'buyer.a@example.com', '+919800000101', '2026-01-01 00:00:00']);
$custA = (int) $pdo->lastInsertId();
$ins->execute(['Mobile Only', null, '+919800000102', null]);
$custM = (int) $pdo->lastInsertId();
$addr = $pdo->prepare("INSERT INTO shop_customer_addresses (customer_id, type, label, recipient_name, phone, house, street, city, state, pincode, is_default) VALUES (?, 'Home', '', 'Lakshmi', '9876543210', '12-3-45', 'Road No. 5', 'Hyderabad', 'Telangana', '500034', 1)");
$addr->execute([$custA]);
$addrA = (int) $pdo->lastInsertId();
$addr->execute([$custM]);
$addrM = (int) $pdo->lastInsertId();
$sessions = new SessionRepo($pdo);
$cookieFor = static function (int $id) use ($sessions): array {
    $token = Tokens::newToken();
    $sessions->create($id, Tokens::sha256($token), (float) (time() + 86400), 'TestAgent');
    return ['Cookie' => 'pf_session=' . $token];
};
$cookieA = $cookieFor($custA);
$cookieM = $cookieFor($custM);
$ip = 0;
$post = static function (string $path, array $body, array $headers = []) use (&$app, &$ip): Response {
    $ip++;
    return $app->handle(Helpers::request('POST', '/api/v1' . $path, ['Origin' => Helpers::ORIGIN] + $headers, $body, '198.51.100.' . ($ip % 250 + 1)));
};
$n = 0;
$bag = [['sku' => 'FAKE-1', 'quantity' => 1]];
/** Starts checkout: [orderNo, razorpayOrderId]. */
$start = static function (array $cookie, int $address, array $extra = []) use ($post, $bag, &$n): array {
    $r = $post('/payments/razorpay/order', ['addressId' => (string) $address, 'lines' => $bag] + $extra, $cookie + ['Idempotency-Key' => 'sf4-key-' . str_pad((string) ++$n, 12, '0', STR_PAD_LEFT)]);
    if ($r->status() !== 201) {
        throw new RuntimeException('start failed: ' . $r->status() . ' ' . $r->body());
    }
    return [$r->decoded()['order']['orderNo'], $r->decoded()['razorpay']['orderId']];
};
$verify = static fn (array $cookie, string $orderId, string $paymentId): Response => $post('/payments/razorpay/verify',
    ['razorpay_order_id' => $orderId, 'razorpay_payment_id' => $paymentId, 'razorpay_signature' => FakeRazorpay::signature($orderId, $paymentId, $GLOBALS['secret'])], $cookie);
/** A webhook call as Razorpay makes it: raw JSON, signed with the webhook secret, no Origin header. */
$hook = static function (string $event, string $orderId, string $paymentId, ?string $signWith = null, bool $sign = true) use (&$app, $hookSecret): Response {
    $raw = json_encode(['entity' => 'event', 'event' => $event, 'payload' => ['payment' => ['entity' => ['id' => $paymentId, 'order_id' => $orderId, 'status' => 'x', 'card' => ['last4' => '1111']]]]]);
    $headers = $sign ? ['X-Razorpay-Signature' => hash_hmac('sha256', (string) $raw, $signWith ?? $hookSecret), 'Content-Type' => 'application/json'] : ['Content-Type' => 'application/json'];
    return $app->handle(Helpers::request('POST', '/api/v1/payments/razorpay/webhook', $headers, (string) $raw, '203.0.113.50'));
};
$order = static function (string $orderNo) use ($pdo): array {
    $st = $pdo->prepare('SELECT status, erp_status, receipt_email FROM shop_orders WHERE order_no = ?');
    $st->execute([$orderNo]);
    return $st->fetch(\PDO::FETCH_ASSOC) ?: [];
};
$erpCalls = static fn (string $orderNo): int => count(array_filter($erp->requests(), static fn (array $r): bool => $r['path'] === '/api/order_create.php' && str_contains((string) ($r['body'] ?? json_encode($r)), $orderNo)));
$smsTo = static fn (string $template, string $orderNo): int => count(array_filter($sms->requests(), static fn (array $r): bool => ($r['query']['templateid'] ?? '') === SmsTemplates::IDS[$template] && str_contains((string) ($r['query']['message'] ?? ''), $orderNo)));
$mails = static function (string $orderNo) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM shop_mail_events WHERE event_key = ?');
    $st->execute(['orderConfirmed:' . $orderNo]);
    return (int) $st->fetchColumn();
};
$mailKey = static function (string $key) use ($pdo): int { // SF4b
    $st = $pdo->prepare('SELECT COUNT(*) FROM shop_mail_events WHERE event_key = ?');
    $st->execute([$key]);
    return (int) $st->fetchColumn();
};

$t->test('webhook signature: good = 200; bad or missing = 400; no secret configured = 503; no origin needed', function () use ($t, $hook, &$app, $makeApp, $settings): void {
    $t->same(200, $hook('payment.authorized', 'order_Unknown000001', 'pay_Unknown00000001')->status(), 'a signed event we do not act on is still 200');
    $t->same(400, $hook('payment.captured', 'order_Unknown000001', 'pay_Unknown00000001', 'wrong-secret')->status(), 'bad signature');
    $t->same(400, $hook('payment.captured', 'order_Unknown000001', 'pay_Unknown00000001', null, false)->status(), 'missing signature');
    $keep = $app;
    $app = $makeApp(['RAZORPAY_WEBHOOK_SECRET' => ''] + $settings);
    $t->same(503, $hook('payment.captured', 'order_Unknown000001', 'pay_Unknown00000001')->status(), 'no secret: refused');
    $app = $keep;
});

$t->test('captured after the browser already verified: no second ERP order, SMS or email', function () use ($t, $start, $verify, $hook, $rzp, $cookieA, $addrA, $order, $erpCalls, $smsTo, $mails): void {
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $t->same(200, $verify($cookieA, $rid, $pid)->status());
    $t->same('PLACED', $order($no)['status']);
    foreach (['payment.captured', 'order.paid', 'payment.captured'] as $event) {
        $t->same(200, $hook($event, $rid, $pid)->status(), $event);
    }
    $t->same([1, 1, 1], [$erpCalls($no), $smsTo('PF_ORDER_PLACED', $no), $mails($no)], 'ERP order, PF_ORDER_PLACED SMS and email: once each');
});

$t->test('captured while the browser never came back: the webhook completes the order (paid, ERP, SMS, email); replays change nothing', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erpCalls, $smsTo, $mails): void {
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $r = $hook('order.paid', $rid, $pid);
    $t->same([200, 'placed'], [$r->status(), $r->decoded()['outcome'] ?? null]);
    $t->same('PLACED', $order($no)['status']);
    $hook('payment.captured', $rid, $pid);
    $t->same([1, 1, 1], [$erpCalls($no), $smsTo('PF_ORDER_PLACED', $no), $mails($no)]);
    $paid = (int) $GLOBALS['pdo']->query('SELECT paid_amount_paise FROM shop_orders WHERE order_no = ' . $GLOBALS['pdo']->quote($no))->fetchColumn();
    $t->same(SmsTemplates::render('PF_ORDER_PLACED', SmsTemplates::orderVars($no, $paid)),
        (string) (array_values(array_filter($GLOBALS['sms']->requests(), static fn (array $q): bool => str_contains((string) ($q['query']['message'] ?? ''), "order $no for")))[0]['query']['message'] ?? ''), 'the exact approved text');
});

$t->test('payment.failed: PF_PAY_FAILED once per payment id (webhook and the browser endpoint share it); a new attempt gets its own', function () use ($t, $start, $hook, $post, $rzp, $cookieA, $addrA, $order, $smsTo): void {
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid, 'failed');
    $hook('payment.failed', $rid, $pid);
    $hook('payment.failed', $rid, $pid);
    $t->same(204, $post('/payments/razorpay/failed', ['razorpay_order_id' => $rid, 'razorpay_payment_id' => $pid], $GLOBALS['cookieA'])->status());
    $t->same(1, $smsTo('PF_PAY_FAILED', $no), 'one SMS for one failed payment');
    $pid2 = $rzp->pay($rid, 'failed');
    $post('/payments/razorpay/failed', ['razorpay_order_id' => $rid, 'razorpay_payment_id' => $pid2], $GLOBALS['cookieA']);
    $post('/payments/razorpay/failed', ['razorpay_order_id' => $rid, 'razorpay_payment_id' => $pid2], $GLOBALS['cookieA']);
    $t->same(2, $smsTo('PF_PAY_FAILED', $no), 'a second failed attempt: one more');
    $t->same('PAYMENT_PENDING', $order($no)['status'], 'a failed payment never changes the order');
    $ok = $rzp->pay($rid);
    $post('/payments/razorpay/failed', ['razorpay_order_id' => $rid, 'razorpay_payment_id' => $ok], $GLOBALS['cookieA']);
    $t->same(2, $smsTo('PF_PAY_FAILED', $no), 'the browser cannot fake a failure: Razorpay says captured, no SMS');
});

$t->test('recovery job: captured -> completed; nothing after 30 min -> expired; authorized waits; younger than 10 min untouched', function () use ($t, $start, $rzp, $cookieA, $addrA, $order, $erpCalls, $smsTo, &$app, $clock): void {
    [$paidNo, $paidRid] = $start($cookieA, $addrA);
    $rzp->pay($paidRid);
    [$idleNo] = $start($cookieA, $addrA);
    [$authNo, $authRid] = $start($cookieA, $addrA);
    $rzp->pay($authRid, 'authorized');
    $service = static fn (): PaymentService => $app->paymentService();
    $t->same([], $service()->recover(), 'all younger than 10 minutes: nothing done');
    $clock->advance(11 * 60);
    $counts = $service()->recover();
    $t->same(['PLACED', 'PAYMENT_PENDING', 'PAYMENT_PENDING'], [$order($paidNo)['status'], $order($idleNo)['status'], $order($authNo)['status']], json_encode($counts));
    $t->same([1, 1], [$erpCalls($paidNo), $smsTo('PF_ORDER_PLACED', $paidNo)]);
    $clock->advance(20 * 60);
    $service()->recover();
    $t->same(['PAYMENT_EXPIRED', 'PAYMENT_PENDING'], [$order($idleNo)['status'], $order($authNo)['status']], 'no payment after 30 min: expired; authorized: waits');
    $service()->recover();
    $t->same(1, $erpCalls($paidNo), 'a second run never orders twice');
    // a capture that arrives after expiry still completes the order (money was taken)
    $late = $rzp->pay((string) $GLOBALS['pdo']->query("SELECT razorpay_order_id FROM shop_orders WHERE order_no = " . $GLOBALS['pdo']->quote($idleNo))->fetchColumn());
    $service()->recover(); // expired orders are not in the pending list: the webhook brings it
    $GLOBALS['hook']('payment.captured', (string) $GLOBALS['pdo']->query("SELECT razorpay_order_id FROM shop_orders WHERE order_no = " . $GLOBALS['pdo']->quote($idleNo))->fetchColumn(), $late);
    // SF4b: a capture after expiry is never sent to the ERP (stock may be gone): paid - needs refund, alert to info@, honest refund email, no SMS
    $t->same('PAID_NOT_FULFILLED', $order($idleNo)['status'], 'late capture after expiry: paid, needs refund');
    $t->same([0, 1, 1, 0], [$erpCalls($idleNo), $GLOBALS['mailKey']('staffAlert:' . $idleNo), $GLOBALS['mailKey']('refundPending:' . $idleNo), $smsTo('PF_ORDER_PLACED', $idleNo)], 'no ERP; alert + refund email once; no SMS');
});

$t->test('SF4b: captured amount or currency differs from the order: no ERP order, needs review, alert to info@ only; replay sends nothing more', function () use ($t, $start, $hook, $verify, $rzp, $cookieA, $addrA, $order, $erpCalls, $mailKey, &$logged): void {
    foreach ([[-100, 'INR'], [0, 'USD']] as [$delta, $cur]) {
        [$no, $rid] = $start($cookieA, $addrA);
        $total = (int) $GLOBALS['pdo']->query('SELECT total_paise FROM shop_orders WHERE order_no = ' . $GLOBALS['pdo']->quote($no))->fetchColumn();
        $pid = $rzp->pay($rid, 'captured', $total + $delta, $cur);
        if ($cur === 'INR') {
            $t->same(409, $verify($cookieA, $rid, $pid)->status(), 'browser verify: refused');
        } else {
            $t->same('mismatch', $hook('payment.captured', $rid, $pid)->decoded()['outcome'] ?? null, 'webhook: refused');
        }
        $hook('payment.captured', $rid, $pid);
        $t->same(['PAID_NOT_FULFILLED', 0, 1, 0], [$order($no)['status'], $erpCalls($no), $mailKey('staffAlert:' . $no), $mailKey('refundPending:' . $no)], 'review, no ERP, one alert, no customer refund email');
    }
    $t->ok(count(array_filter($logged, static fn (string $l): bool => str_contains($l, 'payment.mismatch'))) >= 2, 'mismatch logged');
});

$t->test('GOLIVE2: ERP says COLOUR_SOLD_OUT for a paid order (another order took the piece): ONE automatic full refund, Refunded - out of stock, customer email + PF_REFUND SMS, owner note, no confirmation', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erp, $erpCalls, $smsTo, $mailKey, &$app): void {
    $erp->flag('order_colour');
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $hook('payment.captured', $rid, $pid);
    $hook('order.paid', $rid, $pid);
    $hook('payment.captured', $rid, $pid); // a replay
    $app->paymentService()->recover();
    $erp->flag('order_colour', false);
    $paid = $rzp->payments[$pid]['amount'];
    $t->same([[$paid, 'pf-oos-' . $no]], $rzp->refunds[$pid] ?? [], 'one full refund, idempotency key per order');
    $t->same(['REFUNDED_OUT_OF_STOCK', 1, 1, 1, 1, 0, 0], [$order($no)['status'], $mailKey('refundStarted:' . $no), $mailKey('staffAutoRefund:' . $no), $smsTo('PF_REFUND', $no), $erpCalls($no), $mailKey('staffAlert:' . $no), $mailKey('refundPending:' . $no)], 'status + messages once; no "refund by hand" alert');
    $card = \Pratyangi\Orders\OrderCard::OFF['refundedOos'] ?? '';
    $t->same('Refunded - out of stock', $card, 'My Orders label');
    $t->same(['DONE', 1], array_values($GLOBALS['pdo']->query('SELECT refund_state, refund_tries FROM shop_orders WHERE order_no = ' . $GLOBALS['pdo']->quote($no))->fetch(\PDO::FETCH_NUM)), 'refund state recorded');
    $t->same(['REFUNDED_OUT_OF_STOCK', 1, 0, 0, 0, 0, 0, 0], [$order($no)['status'], $erpCalls($no), $mailKey('staffAlert:' . $no), $mailKey('refundPending:' . $no), $smsTo('PF_ORDER_PLACED', $no), $smsTo('PF_PAY_FAILED', $no), $mailKey('orderConfirmed:' . $no), (int) $GLOBALS['pdo']->query('SELECT COUNT(*) FROM shop_invoices i JOIN shop_orders o ON o.id = i.order_id WHERE o.order_no = ' . $GLOBALS['pdo']->quote($no))->fetchColumn()]); // P8: no confirmation, no invoice number
});

$t->test('GOLIVE2: the refund answer is lost (Razorpay refunded, we never heard): the retry asks Razorpay first and never refunds twice', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erp, $mailKey, &$app): void {
    $erp->flag('order_colour');
    $rzp->loseRefundAnswer = true;
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $hook('payment.captured', $rid, $pid);
    $t->same(['PAID_NOT_FULFILLED', 1, 1], [$order($no)['status'], count($rzp->refunds[$pid] ?? []), $mailKey('staffAlert:' . $no)], 'refunded at Razorpay, answer lost: FAILED here, owner alerted');
    $calls = $rzp->refundCalls;
    $app->paymentService()->recover();
    $app->paymentService()->recover();
    $erp->flag('order_colour', false);
    $t->same(['REFUNDED_OUT_OF_STOCK', 1, $calls], [$order($no)['status'], count($rzp->refunds[$pid] ?? []), $rzp->refundCalls], 'the retry saw amount_refunded: no second refund call');
    $t->same([1, 1], [$mailKey('refundStarted:' . $no), $mailKey('staffAlert:' . $no)], 'customer told once; one alert');
});

$t->test('GOLIVE2: two customers, the same saree, the same minute: the first gets it, the second is refunded automatically (once)', function () use ($t, $start, $hook, $rzp, $cookieA, $cookieM, $addrA, $addrM, $order, $erp, $erpCalls): void {
    [$noA, $ridA] = $start($cookieA, $addrA);
    [$noM, $ridM] = $start($cookieM, $addrM);
    $pidA = $rzp->pay($ridA);
    $pidM = $rzp->pay($ridM);
    $hook('payment.captured', $ridA, $pidA); // first to reach the ERP: placed
    $erp->flag('order_colour'); // the ERP's atomic reservation now refuses the same piece
    $hook('payment.captured', $ridM, $pidM);
    $hook('payment.captured', $ridM, $pidM);
    $erp->flag('order_colour', false);
    $t->same(['PLACED', 'REFUNDED_OUT_OF_STOCK'], [$order($noA)['status'], $order($noM)['status']], 'only one gets the saree');
    $t->same([0, 1, 1, 1], [count($rzp->refunds[$pidA] ?? []), count($rzp->refunds[$pidM] ?? []), $erpCalls($noA), $erpCalls($noM)], 'only the loser refunded, once');
});

$t->test('GOLIVE2: ERP down when paid -> confirming; the recovery job retries the ERP (same order number); sold meanwhile -> one refund; more runs change nothing', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erp, $erpCalls, &$app, $clock): void {
    $erp->flag('order_down');
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $hook('payment.captured', $rid, $pid);
    $t->same(['PAID_PLACING', 0], [$order($no)['status'], count($rzp->refunds[$pid] ?? [])], 'ERP down: paid, confirming, no refund (nothing is known)');
    $erp->flag('order_down', false);
    $erp->flag('order_colour');
    $app->paymentService()->recover();
    $t->same('PAID_PLACING', $order($no)['status'], 'younger than 2 minutes: not retried yet');
    $clock->advance(180);
    $app->paymentService()->recover();
    $app->paymentService()->recover();
    $erp->flag('order_colour', false);
    $t->same(['REFUNDED_OUT_OF_STOCK', 1], [$order($no)['status'], count($rzp->refunds[$pid] ?? [])], 'the ERP answered sold: one refund');
    $t->ok($erpCalls($no) >= 2, 'the ERP was asked again with the same order number');
});

$t->test('GOLIVE2: Razorpay refund fails -> stays "Refund in progress" (visible), owner alert + honest email once; retried by the recovery job until it works', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erp, $mailKey, $smsTo, &$app): void {
    $erp->flag('order_colour');
    $rzp->failRefund = true;
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $hook('payment.captured', $rid, $pid);
    $app->paymentService()->recover();
    $state = static fn (): array => array_values($GLOBALS['pdo']->query('SELECT status, refund_state FROM shop_orders WHERE order_no = ' . $GLOBALS['pdo']->quote($no))->fetch(\PDO::FETCH_NUM));
    $t->same([['PAID_NOT_FULFILLED', 'FAILED'], 0], [$state(), count($rzp->refunds[$pid] ?? [])], 'not refunded, FAILED, still listed as a refund to do');
    $t->same([1, 1, 0], [$mailKey('staffAlert:' . $no), $mailKey('refundPending:' . $no), $smsTo('PF_REFUND', $no)], 'owner alert + "we will refund" once, no refund SMS yet');
    $t->same('Refund in progress', \Pratyangi\Orders\OrderCard::OFF['refund'], 'My Orders shows it');
    $rzp->failRefund = false;
    $app->paymentService()->recover();
    $erp->flag('order_colour', false);
    $t->same([['REFUNDED_OUT_OF_STOCK', 'DONE'], 1, 1, 1], [$state(), count($rzp->refunds[$pid] ?? []), $mailKey('refundStarted:' . $no), $smsTo('PF_REFUND', $no)], 'refunded once when Razorpay is back; customer told');
});

$t->test('GOLIVE2 (review): a payment already PARTLY refunded is never auto-refunded: MANUAL, one owner alert, never retried', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erp, $mailKey, &$app): void {
    $erp->flag('order_colour');
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $rzp->refunds[$pid] = [[500, 'by-hand-in-dashboard']]; // someone refunded ₹5 by hand first
    $calls = $rzp->refundCalls;
    $hook('payment.captured', $rid, $pid);
    $app->paymentService()->recover();
    $app->paymentService()->recover();
    $erp->flag('order_colour', false);
    $state = array_values($GLOBALS['pdo']->query('SELECT status, refund_state, refund_tries FROM shop_orders WHERE order_no = ' . $GLOBALS['pdo']->quote($no))->fetch(\PDO::FETCH_NUM));
    $t->same([['PAID_NOT_FULFILLED', 'MANUAL', 1], $calls, 1, 0], [$state, $rzp->refundCalls, $mailKey('staffAlert:' . $no), $mailKey('refundStarted:' . $no)], 'no refund call, one alert, not retried');
});

$t->test('GOLIVE3: a refund Razorpay already lists (amount_refunded not updated yet) -> no new refund call; the order is marked refunded with THAT refund id', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erp, $mailKey): void {
    $erp->flag('order_colour');
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $rzp->listedOnly[$pid] = [['rfnd_Existing0001', $rzp->payments[$pid]['amount']]];
    $calls = $rzp->refundCalls;
    $hook('payment.captured', $rid, $pid);
    $erp->flag('order_colour', false);
    $ref = (string) $GLOBALS['pdo']->query('SELECT refund_ref FROM shop_orders WHERE order_no = ' . $GLOBALS['pdo']->quote($no))->fetchColumn();
    $t->same(['REFUNDED_OUT_OF_STOCK', 'rfnd_Existing0001', $calls, 1], [$order($no)['status'], $ref, $rzp->refundCalls, $mailKey('refundStarted:' . $no)], 'no refund call; that refund id kept; customer told');
});

$t->test('GOLIVE3: the refund list call fails -> no refund, retried by the recovery job; the owner is alerted only on the 3rd failure; refunded once when it works', function () use ($t, $start, $hook, $rzp, $cookieA, $addrA, $order, $erp, $mailKey, &$app): void {
    $erp->flag('order_colour');
    $rzp->failRefundList = true;
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $calls = $rzp->refundCalls;
    $hook('payment.captured', $rid, $pid);
    $t->same(['PAID_NOT_FULFILLED', 0, $calls], [$order($no)['status'], $mailKey('staffAlert:' . $no), $rzp->refundCalls], '1st failure: no refund, no alert yet');
    $app->paymentService()->recover();
    $t->same(0, $mailKey('staffAlert:' . $no), '2nd failure: still quiet');
    $app->paymentService()->recover();
    $t->same([1, $calls, 'PAID_NOT_FULFILLED'], [$mailKey('staffAlert:' . $no), $rzp->refundCalls, $order($no)['status']], '3rd failure: owner alerted, still no refund call');
    $rzp->failRefundList = false;
    $app->paymentService()->recover();
    $erp->flag('order_colour', false);
    $t->same(['REFUNDED_OUT_OF_STOCK', 1, 1], [$order($no)['status'], count($rzp->refunds[$pid] ?? []), $mailKey('staffAlert:' . $no)], 'refunded once when the list works; one alert in total');
});

$t->test('SF4b: both signature checks compare with hash_equals', function () use ($t): void {
    $src = (string) file_get_contents(dirname(__DIR__) . '/app/Payments/PaymentService.php');
    $t->same(2, preg_match_all('/hash_equals\(hash_hmac\(\'sha256\'/', $src), 'verify + webhook');
    $t->ok(!preg_match('/hash_hmac\([^;]*(===|==)\s*\$signature|\$signature\s*(===|==)/', $src), 'no plain == / === on a signature');
});

$t->test('recovery job lock: a second run while one holds the lock does nothing', function () use ($t): void {
    $lockFile = Helpers::tempDir('pf_sf4lock_') . '/recover.lock';
    $held = fopen($lockFile, 'c');
    flock($held, LOCK_EX);
    $proc = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/recover_payments.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PF_RECOVER_LOCK' => $lockFile] + getenv());
    $out = stream_get_contents($pipes[1]);
    $code = proc_close($proc);
    flock($held, LOCK_UN);
    fclose($held);
    $t->same([0, "another recovery run is still active: skipped\n"], [$code, $out]);
});

$t->test('ERP total differs from the amount paid: order placed but flagged NEEDS_REVIEW; equal total: normal', function () use ($t, $start, $verify, $rzp, $cookieA, $addrA, $order, $erp, &$logged): void {
    $erp->flag('amount_off');
    [$no, $rid] = $start($cookieA, $addrA);
    $verify($cookieA, $rid, $rzp->pay($rid));
    $erp->flag('amount_off', false);
    $t->same(['PLACED', PaymentService::NEEDS_REVIEW], [$order($no)['status'], $order($no)['erp_status']]);
    $t->ok(count(array_filter($logged, static fn (string $l): bool => str_contains($l, 'payment.erp_total_mismatch'))) === 1, 'logged once');
    $erp->flag('amount_echo');
    [$no2, $rid2] = $start($cookieA, $addrA);
    $verify($cookieA, $rid2, $rzp->pay($rid2));
    $erp->flag('amount_echo', false);
    $t->same(['PLACED', 'ALLOCATED'], [$order($no2)['status'], $order($no2)['erp_status']]);
});

$t->test('receipt email: stored on the order only (never on the account) for an account without email; ignored when the account has one; bad address = 422', function () use ($t, $start, $post, $cookieM, $addrM, $cookieA, $addrA, $order, $pdo, $custM): void {
    [$no, $rid] = $start($cookieM, $addrM, ['receiptEmail' => ' Me@Example.com ']);
    $t->same('me@example.com', $order($no)['receipt_email']);
    $GLOBALS['verify']($cookieM, $rid, $GLOBALS['rzp']->pay($rid));
    $t->same('PLACED', $order($no)['status']);
    $t->same(1, count(array_filter($GLOBALS['sent'], static fn (array $m): bool => $m[0] === 'me@example.com')), 'the order email went to the receipt address');
    $st = $pdo->prepare('SELECT email FROM shop_customers WHERE id = ?');
    $st->execute([$custM]);
    $t->same(null, $st->fetchColumn() ?: null, 'the account email is untouched');
    [$no2] = $start($cookieA, $addrA, ['receiptEmail' => 'other@example.com']);
    $t->same(null, $order($no2)['receipt_email'], 'an account with an email ignores it');
    $bad = $post('/payments/razorpay/order', ['addressId' => (string) $addrM, 'lines' => $GLOBALS['bag'], 'receiptEmail' => 'not-an-email'], $cookieM + ['Idempotency-Key' => 'sf4-key-bad-000000001']);
    $t->same(422, $bad->status());
});

// P7: the ERP renames a product after the first Place Order tap: the same checkout tapped again saves the NEW online title; never the internal name
$t->test('P7: ERP rename between bag and pay -> the order shows the new online title (internal name never)', function () use ($t, $post, $cookieA, $addrA, $erp, $pdo): void {
    $erp->flag('renamed', false);
    $key = ['Idempotency-Key' => 'p7-rename-key-000000001'];
    $first = $post('/payments/razorpay/order', ['addressId' => (string) $addrA, 'lines' => $GLOBALS['bag']], $cookieA + $key);
    $t->same(201, $first->status(), 'first tap');
    $no = $first->decoded()['order']['orderNo'];
    $name = static function () use ($pdo, $no): string { $st = $pdo->prepare('SELECT i.name FROM shop_order_items i JOIN shop_orders o ON o.id = i.order_id WHERE o.order_no = ?'); $st->execute([$no]); return (string) $st->fetchColumn(); };
    $t->same('Old Online Title', $name(), 'online title, not the internal "First Saree"');
    $erp->flag('renamed');
    sleep(1); // the ERP client may cache a page for a moment
    $again = $post('/payments/razorpay/order', ['addressId' => (string) $addrA, 'lines' => $GLOBALS['bag']], $cookieA + $key);
    $t->ok(in_array($again->status(), [200, 201], true), 'second tap of the same checkout: ' . $again->status());
    $t->same('Zari Border Crimson Red Fancy Art Silk Saree', $name(), 'the fresh online title after the rename');
    $erp->flag('renamed', false);
    $t->same('Crimson Silk Saree', \Pratyangi\Orders\OrderPricer::title('Crimson Silk Saree', 'Crimson'), 'colour not repeated when the title has it');
    $t->same('Silk Saree (Red)', \Pratyangi\Orders\OrderPricer::title('Silk Saree', 'Red'), 'colour added when missing');
});

$t->test('P7: MAINTENANCE on -> the Razorpay webhook still answers (signature still checked); other API calls 503', function () use ($t, &$app, $makeApp, $settings, $hook, $post, $cookieA): void {
    $keep = $app;
    $app = $makeApp($settings + ['MAINTENANCE' => 'true']);
    try {
        $t->same(200, $hook('payment.authorized', 'order_Unknown000002', 'pay_Unknown00000002')->status(), 'signed webhook passes maintenance');
        $t->same(400, $hook('payment.captured', 'order_Unknown000002', 'pay_Unknown00000002', 'wrong-secret')->status(), 'bad signature still refused');
        $t->same(503, $post('/payments/config', [], $cookieA)->status(), 'the rest of the API is closed');
    } finally {
        $app = $keep;
    }
});

$t->test('P7: coupon with coupons off -> 404 (the page says "This code isn\'t valid."), no crash', function () use ($t, $post, $cookieA): void {
    $r = $post('/checkout/coupon', ['coupon' => 'NOPE10', 'lines' => $GLOBALS['bag']], $cookieA);
    $t->same(404, $r->status(), 'route off when COUPONS_ENABLED is off');
    $t->ok(str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/coupon.js'), "This coupon isn't valid.") && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/coupon.js'), "Sign in to use a coupon."), 'the page messages');
});

$t->test('B2: coupon order paid -> email + PF_ORDER_PLACED once, sent to the ERP with its code (hold removed)', function () use ($t, $start, $hook, $verify, $rzp, $cookieA, $addrA, $order, $erp, $erpCalls, $smsTo, $mails, $pdo, &$logged): void {
    [$no, $rid] = $start($cookieA, $addrA);
    $pdo->prepare('UPDATE shop_orders SET discount_paise = 100, coupon_code = ? WHERE order_no = ?')->execute(['P8TEST', $no]); // a coupon order, as checkout stores it
    $pid = $rzp->pay($rid);
    $verify($cookieA, $rid, $pid);
    $hook('payment.captured', $rid, $pid);
    $t->same([1, 1, 1, 'PLACED'], [$erpCalls($no), $smsTo('PF_ORDER_PLACED', $no), $mails($no), $order($no)['status']]);
    $sentBody = array_values(array_filter($erp->requests(), static fn (array $r): bool => $r['path'] === '/api/order_create.php' && str_contains((string) $r['body'], $no)))[0]['body'] ?? '';
    $t->same('P8TEST', json_decode((string) $sentBody, true)['coupon_code'] ?? null, 'the ERP gets the code');
    $t->ok(count(array_filter($logged, static fn (string $l): bool => str_contains($l, 'coupon_order_held_from_erp'))) === 0, 'no hold logged');
});

$t->test('B2: ERP refuses the coupon (409 COUPON_REJECTED) after payment -> refund email only, no confirm, no invoice number', function () use ($t, $start, $hook, $verify, $rzp, $cookieA, $addrA, $order, $erp, $erpCalls, $pdo, $smsTo, $mailKey): void {
    [$no, $rid] = $start($cookieA, $addrA);
    $pdo->prepare('UPDATE shop_orders SET discount_paise = 100, coupon_code = ? WHERE order_no = ?')->execute(['FIRST20', $no]);
    $erp->flag('coupon_reject');
    try {
        $pid = $rzp->pay($rid);
        $verify($cookieA, $rid, $pid);
        $hook('payment.captured', $rid, $pid);
    } finally {
        $erp->flag('coupon_reject', false);
    }
    $t->same(['PAID_NOT_FULFILLED', 1, 1, 0, 0, 0], [$order($no)['status'], $erpCalls($no), $mailKey('refundPending:' . $no), $smsTo('PF_ORDER_PLACED', $no), $mailKey('orderConfirmed:' . $no), (int) $pdo->query('SELECT COUNT(*) FROM shop_invoices i JOIN shop_orders o ON o.id = i.order_id WHERE o.order_no = ' . $pdo->quote($no))->fetchColumn()]); // p9b: refund email only, no confirm, no invoice number
});

$t->test('B2: coupons on -> the bag quote asks the ERP (FIRST20 2nd order / bridal minimum / inactive rejected with the ERP reason)', function () use ($t, $post, $cookieA, $erp, $makeApp, $settings, &$app): void {
    file_put_contents($erp->dir . '/coupons.json', json_encode(['coupons' => [], 'quotes' => [
        'FIRST20' => ['reason' => 'This offer is for your first order only.'], 'BRIDAL15' => ['reason' => 'Add items worth ₹15,000 or more to use this offer.'], 'SAVE10' => ['discount' => '129.95']]]));
    $keep = $app;
    $app = $makeApp($settings + ['COUPONS_ENABLED' => 'true']);
    try {
        $q = fn (string $c) => $post('/checkout/coupon', ['coupon' => $c, 'lines' => $GLOBALS['bag']], $cookieA);
        $r = $q('FIRST20');
        $t->same([422, 'This offer is for your first order only.'], [$r->status(), json_decode($r->body(), true)['message'] ?? null], 'FIRST20 2nd order');
        $t->same('Add items worth ₹15,000 or more to use this offer.', json_decode($q('BRIDAL15')->body(), true)['message'] ?? null, 'bridal below minimum');
        $t->same('This coupon code is not valid.', json_decode($q('OFF1')->body(), true)['message'] ?? null, 'inactive = unknown to the ERP');
        $ok = $q('SAVE10');
        $t->same([200, 129.95], [$ok->status(), json_decode($ok->body(), true)['discount'] ?? null], 'ERP discount used');
        // p9b: the review step quotes again (delivery phone) before any Razorpay order: a refusal = 422 with the reason, nothing created
        $before = (int) $GLOBALS['pdo']->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn();
        $pay = $post('/payments/razorpay/order', ['addressId' => (string) $GLOBALS['addrA'], 'lines' => $GLOBALS['bag'], 'coupon' => 'FIRST20'], $cookieA + ['Idempotency-Key' => 'sf4-key-p9b-review-01']);
        $t->same([422, 'This offer is for your first order only.', $before], [$pay->status(), json_decode($pay->body(), true)['message'] ?? null, (int) $GLOBALS['pdo']->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn()], 'review step refused, no order, no payment');
    } finally {
        $app = $keep;
        @unlink($erp->dir . '/coupons.json');
    }
});

$t->test('GOLIVE2: expired and used-up coupons (the ERP says why): 422 with the ERP\'s words at the bag AND at payment start, no order; coupon.js shows that message', function () use ($t, $post, $cookieA, $addrA, $erp, &$app, $makeApp, $settings, &$n): void {
    file_put_contents($erp->dir . '/coupons.json', json_encode(['coupons' => [], 'quotes' => [
        'OLD10' => ['reason' => 'This coupon has expired.'], 'GONE10' => ['reason' => 'This coupon has been fully used.']]]));
    $keep = $app;
    $app = $makeApp($settings + ['COUPONS_ENABLED' => 'true']);
    try {
        foreach (['OLD10' => 'This coupon has expired.', 'GONE10' => 'This coupon has been fully used.'] as $code => $why) {
            $q = $post('/checkout/coupon', ['coupon' => $code, 'lines' => $GLOBALS['bag']], $cookieA);
            $t->same([422, $why, 'coupon'], [$q->status(), $q->decoded()['message'] ?? null, $q->decoded()['field'] ?? null], $code . ' at the bag');
            $before = (int) $GLOBALS['pdo']->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn();
            $s = $post('/payments/razorpay/order', ['addressId' => (string) $addrA, 'lines' => $GLOBALS['bag'], 'coupon' => $code], $cookieA + ['Idempotency-Key' => 'sf4-key-' . str_pad((string) ++$n, 12, '0', STR_PAD_LEFT)]);
            $t->same([422, $why], [$s->status(), $s->decoded()['message'] ?? null], $code . ' at payment start');
            $t->same($before, (int) $GLOBALS['pdo']->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn(), $code . ': no order saved');
        }
        $t->ok(str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/coupon.js'), "r.s === 422 && r.d.message && r.d.field !== 'lines' ? r.d.message"), 'coupon.js prints the server message for a 422');
        $cj = (string) file_get_contents(dirname(__DIR__) . '/public/assets/coupon.js');
        $pj = (string) file_get_contents(dirname(__DIR__) . '/public/assets/checkout-pay.js');
        $t->ok(str_contains($cj, "rm.textContent = 'Remove'") && str_contains($cj, "keep(''); held.setAttribute('data-pf-coupon-applied', ''); input.value = '';") && str_contains($cj, "if (row) row.remove();") && str_contains($cj, 'q(\'total\').textContent = baseTotal'), 'COUP2: Remove next to an applied coupon clears it, the row and the total');
        $t->ok(str_contains($pj, "res.status === 422 && res.data.field === 'coupon' && win.PratyangiCoupon") && str_contains($pj, "This offer can't be used. Coupon removed. Tap Pay again."), 'COUP2: Pay refuses the coupon -> it is removed and Pay works again');
    } finally {
        $app = $keep;
        @unlink($erp->dir . '/coupons.json');
    }
});

$t->test('P8: ERP down -> email + SMS sent once at payment; the later ERP retry does not resend', function () use ($t, $start, $hook, $verify, $rzp, $cookieA, $addrA, $order, $erp, $erpCalls, $smsTo, $mails, &$app): void {
    [$no, $rid] = $start($cookieA, $addrA);
    $pid = $rzp->pay($rid);
    $erp->flag('order_down');
    $verify($cookieA, $rid, $pid);
    $t->same(['PAID_PLACING', 1, 1], [$order($no)['status'], $mails($no), $smsTo('PF_ORDER_PLACED', $no)]);
    $erp->flag('order_down', false);
    $hook('payment.captured', $rid, $pid); // the retry: ERP leg completes now
    $t->same(['PLACED', 1, 1, 1], [$order($no)['status'], $mails($no), $smsTo('PF_ORDER_PLACED', $no), count(array_filter($GLOBALS['sent'], static fn (array $m): bool => str_contains($m[1], $no)))]);
});

// ---- p11b C4/C5: notify-me + restock email, and a sold-out line refused by the server
$alerts = static function () use ($pdo): array { return $pdo->query('SELECT email, sku, colour_id, notified_at FROM shop_stock_alerts ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC); };
$t->test('p11b C4: notify-me on a sold-out product is saved (201); in stock = 409; bad email = 422', function () use ($t, $post, $erp, $alerts, &$app, $makeApp, $settings): void {
    $app = $makeApp(['CATALOG_CACHE_SECONDS' => '0'] + $settings); // stock flips must be seen at once
    $erp->flag('stock_ok', false); // FAKE-1 now has 0 pieces
    $r = $post('/catalog/notify', ['email' => ' Fan@Example.com ', 'sku' => 'FAKE-1', 'colourId' => 0]);
    $t->same(201, $r->status(), $r->body());
    $t->same([['colour_id' => 0, 'email' => 'fan@example.com', 'sku' => 'FAKE-1', 'notified_at' => null]], array_map(static fn (array $a): array => ['colour_id' => (int) $a['colour_id']] + $a, $alerts()));
    $t->same(422, $post('/catalog/notify', ['email' => 'nope', 'sku' => 'FAKE-1'])->status(), 'bad email');
    $erp->flag('stock_ok');
    $t->same(409, $post('/catalog/notify', ['email' => 'fan2@example.com', 'sku' => 'FAKE-1', 'colourId' => 0])->status(), 'in stock now');
});
$t->test('p11b C4: the same email + sku + colour twice = one row', function () use ($t, $post, $erp, $alerts): void {
    $erp->flag('stock_ok', false);
    $t->same(201, $post('/catalog/notify', ['email' => 'fan@example.com', 'sku' => 'FAKE-1', 'colourId' => 0])->status());
    $erp->flag('stock_ok');
    $t->same(1, count($alerts()), 'deduped');
});
$t->test('v54g: notify by mobile (201, one row per mobile), bad mobile 422; admin list: HTTPS + key, counts per sku+colour', function () use ($t, $post, $erp, $pdo, &$app, $makeApp, $settings): void {
    $key = str_repeat('k', 40);
    $app = $makeApp(['CATALOG_CACHE_SECONDS' => '0', 'NOTIFY_ADMIN_KEY' => $key] + $settings);
    $erp->flag('stock_ok', false);
    $t->same(201, $post('/catalog/notify', ['mobile' => '98765 43210', 'sku' => 'FAKE-1', 'colourId' => 0])->status());
    $t->same(201, $post('/catalog/notify', ['mobile' => '9876543210', 'sku' => 'FAKE-1', 'colourId' => 0])->status());
    $t->same(422, $post('/catalog/notify', ['mobile' => '12345', 'sku' => 'FAKE-1', 'colourId' => 0])->status(), 'bad mobile');
    $erp->flag('stock_ok');
    $t->same(1, (int) $pdo->query("SELECT COUNT(*) FROM shop_stock_alerts WHERE mobile = '+919876543210' AND email IS NULL")->fetchColumn(), 'one mobile row, no email');
    $get = static fn (array $h, bool $https, string $q = ''): \Pratyangi\Http\Response => $app->handle(new \Pratyangi\Http\Request('GET', '/api/v1/admin/notify-requests' . $q, $h, '', '198.51.100.9', false, $https));
    $t->same(403, $get(['Authorization' => 'Bearer ' . $key], false)->status(), 'http refused');
    $t->same(401, $get([], true)->status(), 'no key');
    $t->same(401, $get(['Authorization' => 'Bearer wrong' . $key], true)->status(), 'wrong key');
    $r = $get(['Authorization' => 'Bearer ' . $key], true, '?status=pending');
    $j = json_decode($r->body(), true);
    $t->same(200, $r->status(), $r->body());
    $t->same([['sku' => 'FAKE-1', 'colourId' => 0, 'pending' => 2, 'notified' => 0]], $j['counts']);
    $t->same(['+919876543210', 'pending'], [$j['rows'][0]['mobile'], $j['rows'][0]['status']]);
    $pdo->exec('DELETE FROM shop_stock_alerts WHERE mobile IS NOT NULL'); // the restock test below counts email rows only
});
$t->test('p11b C5: restock 0 -> >0 sends one email per alert, marks it, no SMS; no old copy = nothing', function () use ($t, $pdo, $mailer, $clock, $logger, $sms, $alerts, &$logged): void {
    $mail = new \Pratyangi\Mail\EventMail($mailer, \Pratyangi\Mail\EventMail::claimInDb($pdo), \Pratyangi\Mail\EventMail::releaseInDb($pdo), true, $clock, $logger);
    $bis = new \Pratyangi\Catalog\BackInStock(static fn (): \PDO => $pdo, static fn () => $mail, $logger);
    $item = static fn (int $n): array => ['sku' => 'FAKE-1', 'name' => 'First Saree', 'colours' => [], 'availableQuantity' => $n];
    $smsBefore = count($sms->requests());
    $t->same(0, $bis->onRefresh([], [$item(5)]), 'no old copy');
    $t->same(0, $bis->onRefresh([$item(0)], [$item(0)]), 'still 0');
    $t->same(1, $bis->onRefresh([$item(0)], [$item(5)]), 'restocked');
    $t->ok($alerts()[0]['notified_at'] !== null, 'marked');
    $t->same(0, $bis->onRefresh([$item(0)], [$item(5)]), 'not twice');
    $t->same(1, (int) $pdo->query("SELECT COUNT(*) FROM shop_mail_events WHERE event_key LIKE 'backInStock:%'")->fetchColumn(), 'one email');
    $t->same($smsBefore, count($sms->requests()), 'no SMS');
    $t->ok(count(array_filter($logged, static fn (string $l): bool => str_contains($l, 'notify.restock_sent'))) === 1, 'logged once with count');
});
$t->test('p11b: a sold-out item sent by the bag is refused by the server (409 out-of-stock), no order', function () use ($t, $post, $erp, $cookieA, $addrA, $pdo): void {
    $erp->flag('stock_ok', false);
    $before = (int) $pdo->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn();
    $r = $post('/payments/razorpay/order', ['addressId' => (string) $addrA, 'lines' => [['sku' => 'FAKE-1', 'quantity' => 1]]], $cookieA + ['Idempotency-Key' => 'sf4-soldout-000000000001']);
    $erp->flag('stock_ok');
    $t->same(409, $r->status(), $r->body());
    $t->same('out-of-stock', $r->decoded()['code'] ?? null);
    $t->same($before, (int) $pdo->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn(), 'no order row');
});
// ---- p12 B5/B7: the delivery charge (₹184 below ₹2,000 after coupon) is in the order and the Razorpay amount; an unserviceable pin blocks checkout
$t->test('p12 B5: 1999 -> 184, 2000 -> 0 (Config rule, rupees in settings)', function () use ($t): void {
    $c = Helpers::config(['SHIPPING_FLAT' => '184', 'FREE_SHIPPING_MIN' => '2000']);
    $t->same([18400, 0, 0], [$c->shippingPaise(199900), $c->shippingPaise(200000), $c->shippingPaise(250000)]);
});
$shipStart = static function (array $extraSettings, array $body, string $key) use (&$app, $makeApp, $settings, $post, $cookieA, $addrA): Response {
    $keep = $app;
    $app = $makeApp($settings + $extraSettings);
    try {
        return $post('/payments/razorpay/order', ['addressId' => (string) $addrA, 'lines' => $GLOBALS['bag']] + $body, $cookieA + ['Idempotency-Key' => $key]);
    } finally {
        $app = $keep;
    }
};
$goods = 0;
$t->test('p12 B5 / v54: below the free minimum -> zone A (500034, map) 1 saree = 90 saved on the order and inside the Razorpay amount', function () use ($t, $shipStart, $pdo, &$goods): void {
    $r = $shipStart(['FREE_SHIPPING_MIN' => '99999999'], [], 'sf4-p12-ship-below-0001');
    $t->same(201, $r->status(), $r->body());
    $st = $pdo->prepare('SELECT shipping_paise, total_paise, items_total_paise FROM shop_orders WHERE order_no = ?');
    $st->execute([$r->decoded()['order']['orderNo']]);
    $row = $st->fetch(\PDO::FETCH_ASSOC);
    $goods = (int) $row['items_total_paise'];
    $t->same([9000, $goods + 9000, $goods + 9000], [(int) $row['shipping_paise'], (int) $row['total_paise'], $r->decoded()['razorpay']['amountPaise']], 'shipping, total, Razorpay amount');
});
$t->test('p12 B5: at the free minimum -> shipping 0, Razorpay amount = goods', function () use ($t, $shipStart, &$goods): void {
    $r = $shipStart(['FREE_SHIPPING_MIN' => (string) intdiv($goods, 100)], [], 'sf4-p12-ship-free-00001');
    $t->same([201, $goods], [$r->status(), $r->decoded()['razorpay']['amountPaise'] ?? null], $r->body());
});
$t->test('p12 B5 / v54: a coupon that drops the goods below the minimum -> the zone charge (90)', function () use ($t, $shipStart, $erp, &$goods): void {
    file_put_contents($erp->dir . '/coupons.json', json_encode(['coupons' => [], 'quotes' => ['SAVE10' => ['discount' => '129.95']]]));
    try {
        $r = $shipStart(['FREE_SHIPPING_MIN' => (string) intdiv($goods, 100), 'COUPONS_ENABLED' => 'true'], ['coupon' => 'SAVE10'], 'sf4-p12-ship-coupon-001');
        $t->same([201, $goods - 12995 + 9000], [$r->status(), $r->decoded()['razorpay']['amountPaise'] ?? null], $r->body());
    } finally {
        @unlink($erp->dir . '/coupons.json');
    }
});
$t->test('v54: Pay with a charge different from the server\'s (rates changed) -> 409 shipping-changed with the new amount, no order; the same charge -> 201', function () use ($t, $shipStart, $pdo): void {
    $before = (int) $pdo->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn();
    $r = $shipStart(['FREE_SHIPPING_MIN' => '99999999'], ['shippingPaise' => 18400], 'sf4-v54-ship-changed-01');
    $t->same([409, 'shipping-changed', $before], [$r->status(), $r->decoded()['code'] ?? null, (int) $pdo->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn()], $r->body());
    $t->contains('₹90', (string) ($r->decoded()['message'] ?? ''), 'the new charge is in the message');
    $r = $shipStart(['FREE_SHIPPING_MIN' => '99999999'], ['shippingPaise' => 9000], 'sf4-v54-ship-changed-01'); // same key: the refused try made no order
    $t->same(201, $r->status(), $r->body());
});
$t->test('p12 B7: the courier says the pincode is not serviceable -> 422, no order, nothing at Razorpay', function () use ($t, $shipStart, $pdo): void {
    $dir = Helpers::tempDir('pf_cache_');
    @mkdir($dir . '/pincode', 0775, true);
    file_put_contents($dir . '/pincode/pin_500034.json', json_encode(['at' => time() + 86400 * 400, 'r' => ['serviceable' => false, 'prepaid' => false, 'days' => null, 'city' => null, 'state' => null]]));
    $before = (int) $pdo->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn();
    $r = $shipStart(['CATALOG_CACHE_DIR' => $dir], [], 'sf4-p12-ship-nopin-0001');
    $t->same([422, "We can't deliver to this pincode yet", $before], [$r->status(), $r->decoded()['message'] ?? null, (int) $pdo->query('SELECT COUNT(*) FROM shop_orders')->fetchColumn()]);
});
$t->test('logs: no webhook secret, no card data', function () use ($t, &$logged, $hookSecret): void {
    $all = implode("\n", $logged);
    // p16: card-like = a 13-19 digit run (no digit/letter either side, so never part of a hex id) that passes Luhn; the test card's last4 value is matched as a quoted value
    $cards = static fn (string $text): array => array_values(array_filter(preg_match_all('/(?<![0-9A-Za-z])\d{13,19}(?![0-9A-Za-z])/', $text, $m) ? $m[0] : [], static function (string $n): bool {
        $sum = 0;
        foreach (str_split(strrev($n)) as $i => $d) { $d = (int) $d * ($i % 2 ? 2 : 1); $sum += $d > 9 ? $d - 9 : $d; }
        return $sum % 10 === 0;
    }));
    $t->ok($cards('id 4111111111111111 end') === ['4111111111111111'] && $cards('req cd811114663c-4111111111111111a') === [] && $cards('4111111111111112') === [], 'the card matcher itself works');
    $t->ok(!str_contains($all, $hookSecret) && !str_contains($all, 'last4') && !preg_match('/(?<![0-9A-Za-z])1111(?![0-9A-Za-z])/', $all) && $cards($all) === [], 'clean: ' . implode(' | ', array_map(static fn (string $l): string => substr($l, 0, 160), preg_grep('/(?<![0-9A-Za-z])1111(?![0-9A-Za-z])|last4/', $logged))) . ' ' . implode(',', $cards($all)));
    $t->ok(str_contains($all, 'payment.webhook'), 'every event logged by name');
});
$t->test('GOLIVE1 limits: per signed-in customer, not per address; a failed start is given back; a rejected coupon code counts; the 429 says the real wait', function () use ($t, $pdo, $makeApp, $settings, $cookieA, $cookieM, $addrA, $bag): void {
    $t->same(['payment_order' => [8, 600, false], 'coupon' => [15, 600, false]], array_intersect_key(\Pratyangi\Http\RateLimiter::BUCKETS, ['payment_order' => 1, 'coupon' => 1]), 'payment start 8 / 10 min, coupon 15 / 10 min');
    $pdo->exec('DELETE FROM shop_rate_limits'); // earlier tests counted under raised limits
    $low = $makeApp($settings + ['COUPONS_ENABLED' => 'true'], ['payment_order' => 2, 'coupon' => 2, 'payment_verify' => 100000]);
    $p = static fn (string $path, array $body, array $h): Response => $low->handle(Helpers::request('POST', '/api/v1' . $path, ['Origin' => Helpers::ORIGIN] + $h, $body, '203.0.113.9'));
    $coupon = static fn (array $cookie): Response => $p('/checkout/coupon', ['coupon' => 'FIRST20', 'lines' => $bag], $cookie);
    $t->same([422, 422], [$coupon($cookieA)->status(), $coupon($cookieA)->status()], 'two rejected codes');
    $r = $coupon($cookieA);
    $t->same(429, $r->status(), 'a rejected coupon code counts (no free guessing): the 3rd is refused');
    $t->ok(preg_match('/^Too many attempts\. Please try again in \d+ (seconds|minutes)\.$/', (string) (json_decode($r->body(), true)['message'] ?? '')) === 1, 'the real wait: ' . $r->body());
    $t->ok(($r->header('Retry-After') ?? '') !== '', 'Retry-After sent');
    $t->same(422, $coupon($cookieM)->status(), 'another customer on the same address is not blocked');
    $key = static fn (string $p, int $i): string => $p . str_pad((string) $i, 12, '0', STR_PAD_LEFT);
    foreach (range(1, 4) as $i) {
        $bad = $p('/payments/razorpay/order', ['addressId' => '999999', 'lines' => $bag], $cookieA + ['Idempotency-Key' => $key('golive-bad-', $i)]);
        $t->ok($bad->status() >= 400 && $bad->status() !== 429, 'failed start ' . $i . ' (' . $bad->status() . ') is given back');
    }
    $start = static fn (int $i): int => $p('/payments/razorpay/order', ['addressId' => (string) $addrA, 'lines' => $bag], $cookieA + ['Idempotency-Key' => $key('golive-ok-', $i)])->status();
    $t->same(201, $start(1), 'first real start');
    $t->same([200, 200, 200, 200, 200], array_map(static fn (): int => $start(1), range(1, 5)), 'the confirming screen re-posts the same key: replays are not counted');
    $t->same(201, $start(2), 'second real start after four failed ones and five replays');
    $third = $p('/payments/razorpay/order', ['addressId' => (string) $addrA, 'lines' => $bag], $cookieA + ['Idempotency-Key' => $key('golive-ok-', 3)]);
    $t->same(429, $third->status(), 'the 3rd real start is refused');
    $t->ok(str_contains($third->body(), 'Please try again in '), 'with the real wait');
});
} finally {
    $sms->stop();
    $erp->stop();
}
exit($t->finish());
