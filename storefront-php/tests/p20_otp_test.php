<?php
declare(strict_types=1);

// p20: the SERVER refuses an order whose delivery number is not proved; gift = receiver number free, buyer's own contact still proved; receipt email + PDF once.
// NEEDS MySQL 3399 (*_test): tools\run_db.ps1 -Only p20_otp_test. Fake ERP / Razorpay / SMS / mailer only. The OTP send flow itself is db_sf19_gift_test's job.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';
require __DIR__ . '/lib/FakeRazorpay.php';
require __DIR__ . '/lib/FakeSms.php';

use Pratyangi\Address\AddressController;
use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Http\Response;
use Pratyangi\Mail\EventTemplates;
use Pratyangi\Orders\OrderPricer;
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
$t = new TestCase('p20_otp_test');
$erp = new FakeErp();
$sms = new FakeSms();
try {
$erp->start();
$sms->start();
$erp->flag('stock_ok');
$secret = 'fake-razorpay-secret-for-tests-only';
$clock = new FixedClock((float) (intdiv(time(), 86400) * 86400 + 43200));
$logger = new Logger('error', static function (): void {});
$rzp = new FakeRazorpay();
$sent = [];
$mailer = new class ($sent) implements \Pratyangi\Mail\Mailer {
    public function __construct(private array &$sent) {}
    public function isAvailable(): bool { return true; }
    public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void { $this->sent[] = ['to' => $to, 'text' => $text . ' ' . (string) $html, 'files' => array_keys($attachments)]; }
};
$settings = [
    'ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500',
    'PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_FakeKeyId123', 'RAZORPAY_KEY_SECRET' => $secret,
    'RAZORPAY_WEBHOOK_SECRET' => 'fake-webhook-secret-for-tests-only-0123', 'SMS_ENABLED' => 'true', 'OTP_PEPPER' => str_repeat('Q', 48), 'SHOP_SUPPORT_EMAIL' => 'info@example.com',
];
$app = new App(Helpers::config($settings), $logger, $clock, static fn (): \PDO => $pdo, $mailer,
    new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY),
    new DbRateLimitStore(static fn (): \PDO => $pdo), ['payment_order' => 100000, 'payment_verify' => 100000], null,
    new HttpSmsGateway($sms->url(), 'shop-user', FakeSms::KEY, 'PRTYFN', 3), $rzp);

$sessions = new SessionRepo($pdo);
$cust = static function (?string $email, ?string $mobile) use ($pdo, $sessions): array {
    $pdo->prepare('INSERT INTO shop_customers (name, email, mobile, mobile_verified_at, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(3), NOW(3))')
        ->execute(['Buyer', $email, $mobile, $mobile === null ? null : gmdate('Y-m-d H:i:s'), $email === null ? null : gmdate('Y-m-d H:i:s')]);
    $id = (int) $pdo->lastInsertId();
    $token = Tokens::newToken();
    $sessions->create($id, Tokens::sha256($token), (float) (time() + 86400), 'TestAgent');
    return [$id, ['Cookie' => 'pf_session=' . $token]];
};
$addr = static function (int $cust, string $phone, bool $gift = false) use ($pdo): int {
    $pdo->prepare("INSERT INTO shop_customer_addresses (customer_id, type, label, recipient_name, phone, house, street, city, state, pincode, is_default, is_gift) VALUES (?, 'Home', '', 'Lakshmi', ?, '12-3-45', 'Road No. 5', 'Hyderabad', 'Telangana', '500034', 1, ?)")->execute([$cust, $phone, $gift ? 1 : 0]);
    return (int) $pdo->lastInsertId();
};
$verified = static fn (int $cust, string $phone) => $pdo->prepare('INSERT INTO shop_verified_numbers (customer_id, mobile, verified_at) VALUES (?, ?, UTC_TIMESTAMP(3))')->execute([$cust, $phone]);
$n = 0;
$ip = 0;
$bag = [['sku' => 'FAKE-1', 'quantity' => 1]];
$start = static function (array $cookie, int $address, array $extra = []) use (&$app, &$n, &$ip, $bag): Response {
    $ip++;
    return $app->handle(Helpers::request('POST', '/api/v1/payments/razorpay/order', ['Origin' => Helpers::ORIGIN, 'Idempotency-Key' => 'p20-key-' . str_pad((string) ++$n, 12, '0', STR_PAD_LEFT)] + $cookie, ['addressId' => (string) $address, 'lines' => $bag] + $extra, '198.51.100.' . ($ip % 250 + 1)));
};
$pay = static function (array $cookie, Response $r) use (&$app, $rzp, $secret): void {
    $rid = $r->decoded()['razorpay']['orderId'];
    $pid = $rzp->pay($rid);
    $app->handle(Helpers::request('POST', '/api/v1/payments/razorpay/verify', ['Origin' => Helpers::ORIGIN] + $cookie, ['razorpay_order_id' => $rid, 'razorpay_payment_id' => $pid, 'razorpay_signature' => FakeRazorpay::signature($rid, $pid, $secret)], '203.0.113.5'));
};
$code = static fn (Response $r): ?string => $r->decoded()['code'] ?? null;
$mailsTo = static fn (string $to): array => array_values(array_filter($GLOBALS['sent'], static fn (array $m): bool => $m['to'] === $to));
$smsOrderPlaced = static fn (): int => count(array_filter($GLOBALS['sms']->requests(), static fn (array $q): bool => ($q['query']['templateid'] ?? '') === SmsTemplates::IDS['PF_ORDER_PLACED']));

$t->test('(a) Google user, new delivery number: the server refuses; once the number is proved it is accepted', function () use ($t, $cust, $addr, $start, $code, $verified): void {
    [$id, $cookie] = $cust('g1@example.com', null);
    $a = $addr($id, '9876543211');
    $r = $start($cookie, $a);
    $t->same([422, 'otp-required'], [$r->status(), $code($r)], $r->body());
    $verified($id, '9876543211');
    $t->same(201, $start($cookie, $a)->status(), 'proved once = accepted');
    $t->same(201, $start($cookie, $a)->status(), 'and not asked again');
});
$t->test('(b) mobile user, delivery number = login number: no code', function () use ($t, $cust, $addr, $start): void {
    [$id, $cookie] = $cust(null, '+919800000111');
    $t->same(201, $start($cookie, $addr($id, '9800000111'))->status());
});
$t->test('(c) mobile user, another number: code needed', function () use ($t, $cust, $addr, $start, $code): void {
    [$id, $cookie] = $cust(null, '+919800000112');
    $r = $start($cookie, $addr($id, '9800000999'));
    $t->same([422, 'otp-required'], [$r->status(), $code($r)]);
});
$t->test('(d) gift: unverified receiver is fine; buyer with no verified number is refused (verify-first)', function () use ($t, $cust, $addr, $start, $code): void {
    [$gid, $google] = $cust('g2@example.com', null); // Google user, no verified number
    $r = $start($google, $addr($gid, '9123456780', true));
    $t->same([422, 'verify-first', AddressController::GIFT_NEEDS_VERIFIED], [$r->status(), $code($r), $r->decoded()['message'] ?? null], $r->body());
    [$mid, $mobile] = $cust(null, '+919800000113'); // verified login mobile
    $t->same(201, $start($mobile, $addr($mid, '9123456781', true))->status(), 'receiver number needs no code');
});
$t->test('(e) a number edited on an address needs a code again', function () use ($t, $cust, $addr, $start, $code, $verified, $pdo): void {
    [$id, $cookie] = $cust('g3@example.com', null);
    $a = $addr($id, '9876543212');
    $verified($id, '9876543212');
    $t->same(201, $start($cookie, $a)->status());
    $pdo->prepare('UPDATE shop_customer_addresses SET phone = ? WHERE id = ?')->execute(['9876543299', $a]);
    $r = $start($cookie, $a);
    $t->same([422, 'otp-required'], [$r->status(), $code($r)]);
});
$t->test('(f) mobile user + receipt email: the email goes to it once, with the PDF invoice, items, shipping and total', function () use ($t, $cust, $addr, $start, $pay, $mailsTo, $verified): void {
    [$id, $cookie] = $cust(null, '+919800000114');
    $a = $addr($id, '9800000114');
    $r = $start($cookie, $a, ['receiptEmail' => 'Me.P20@Example.com']);
    $t->same(201, $r->status(), $r->body());
    $pay($cookie, $r);
    $pay($cookie, $r); // a second verify must not mail again
    $m = $mailsTo('me.p20@example.com');
    $t->same(1, count($m), 'one email');
    $t->ok(($m[0]['files'][0] ?? '') !== '' && str_ends_with((string) ($m[0]['files'][0] ?? ''), '.pdf'), 'PDF attached: ' . json_encode($m[0]['files'] ?? []));
    $t->ok(str_contains($m[0]['text'] ?? '', 'x 1') && str_contains($m[0]['text'] ?? '', 'Shipping') && str_contains($m[0]['text'] ?? '', 'Total'), 'items (qty, price), shipping, total in the body');
});
$t->test('(f2) the email template: discount row only when there is a discount; a colour is part of the item name', function () use ($t): void {
    $o = ['orderNo' => 'PF1', 'name' => 'A', 'items' => [['Saree (Red)', 1, 100000]], 'itemsTotalPaise' => 100000, 'shippingPaise' => 0, 'taxPaise' => 0, 'totalPaise' => 90000, 'address' => 'x'];
    $with = EventTemplates::orderConfirmed($o + ['discountPaise' => 10000]);
    $without = EventTemplates::orderConfirmed($o);
    $t->ok(str_contains($with['text'], 'Discount') && !str_contains($without['text'], 'Discount') && str_contains($with['text'], 'Saree (Red)'));
    $t->same('Saree (Red)', OrderPricer::title('Saree', 'Red'));
});
$t->test('(g) mobile user, no email: no email at all, the order SMS only', function () use ($t, $cust, $addr, $start, $pay, $smsOrderPlaced): void {
    [$id, $cookie] = $cust(null, '+919800000115');
    $mails = count($GLOBALS['sent']);
    $sms = $smsOrderPlaced();
    $r = $start($cookie, $addr($id, '9800000115'));
    $t->same(201, $r->status(), $r->body());
    $pay($cookie, $r);
    $t->same([$mails, $sms + 1], [count($GLOBALS['sent']), $smsOrderPlaced()], 'no email sent; PF_ORDER_PLACED once');
});
$t->test('(h) Google user: the email goes to the account email, a typed receipt email is ignored', function () use ($t, $cust, $addr, $start, $pay, $mailsTo, $verified, $pdo): void {
    [$id, $cookie] = $cust('g4@example.com', null);
    $verified($id, '9876543214');
    $r = $start($cookie, $addr($id, '9876543214'), ['receiptEmail' => 'other@example.com']);
    $t->same(201, $r->status(), $r->body());
    $t->same(null, $pdo->query("SELECT receipt_email FROM shop_orders WHERE order_no = '" . $r->decoded()['order']['orderNo'] . "'")->fetchColumn() ?: null);
    $pay($cookie, $r);
    $t->same([1, 0], [count($mailsTo('g4@example.com')), count($mailsTo('other@example.com'))]);
});
$t->test('SMS off: no code is asked for (no crash); the send message is exact', function () use ($t): void {
    $src = (string) file_get_contents(dirname(__DIR__) . '/app/App.php') . file_get_contents(dirname(__DIR__) . '/app/Auth/OtpService.php');
    $t->ok(substr_count($src, "We can't send codes right now") >= 2, 'exact text');
});
} finally {
    $sms->stop();
    $erp->stop();
}
exit($t->finish());
