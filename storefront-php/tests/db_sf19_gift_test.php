<?php
declare(strict_types=1);

// NEEDS MySQL (see tests/lib/DbGuard.php). Run: tools\run_db.ps1 -Only db_sf19_gift_test
// SF19-7: the delivery number and gift addresses. SMS off/on (log gateway) x gift off/on x [same = the account's own number, changed, new].
// SMS on + not a gift: an unproved number needs a code before the save; proving the account's own number verifies the account number too; a
// delivery number never changes the account number. Gift: no code, any valid 6-9 number, only for a buyer with a verified email or mobile.
// Also: wrong code, the number code shares the sign-in code limit (otp_ip), is_gift on the order and in the ERP payload, the COD guard.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\Address\AddressController;
use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Erp\MockErp;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\NullMailer;
use Pratyangi\Orders\OrderProblem;
use Pratyangi\Orders\OrderRepo;
use Pratyangi\Payments\PaymentService;
use Pratyangi\Security\Tokens;
use Pratyangi\Sms\LogSmsGateway;
use Pratyangi\Support\Logger;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$pdo->exec('DELETE FROM shop_verified_numbers');
$t = new TestCase('db_sf19_gift_test');
$clock = new FixedClock((float) time());
$dir = Helpers::tempDir('pf_gift_');
register_shutdown_function(static fn () => Helpers::rmTree($dir));
$smsFile = $dir . '/sms.log';
$build = static function (bool $sms, array $limits = ['otp_ip' => 100000, 'otp_verify' => 100000]) use ($pdo, $clock, $smsFile): App {
    $config = Helpers::config(['OTP_PEPPER' => str_repeat('Q', 48), 'SMS_ENABLED' => $sms ? 'true' : 'false', 'SMS_MODE' => 'log', 'SMS_LOG_PATH' => $smsFile]);
    return new App($config, new Logger('error', static function (): void {
    }), $clock, static fn (): \PDO => $pdo, new NullMailer(), new MockErp($config->erpMockFile, $config->erpPriceRule, $config->erpTaxMode),
        new DbRateLimitStore(static fn (): \PDO => $pdo), $limits, null, new LogSmsGateway($smsFile, $clock));
};
$sessions = new SessionRepo($pdo);
$n = 0;
/** A buyer: account mobile (unverified unless $mobileOk), email verified or not. @return array{0:int,1:array<string,string>} */
$buyer = static function (?string $mobile, bool $emailOk = true, bool $mobileOk = false) use ($pdo, $sessions, &$n): array {
    $n++;
    $pdo->prepare('INSERT INTO shop_customers (name, email, mobile, mobile_verified_at, password_hash, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(3), NOW(3))')
        ->execute(['Asha Rao', 'gift' . $n . '@example.com', $mobile, $mobileOk ? gmdate('Y-m-d H:i:s') : null, 'x', $emailOk ? gmdate('Y-m-d H:i:s') : null]);
    $id = (int) $pdo->lastInsertId();
    $token = Tokens::newToken();
    $sessions->create($id, Tokens::sha256($token), (float) (time() + 86400), 'TestAgent');
    return [$id, ['Cookie' => 'pf_session=' . $token]];
};
$call = static fn (App $app, string $method, string $path, array $cookie, ?array $body = null, string $ip = '203.0.113.9') => $app->handle(Helpers::request($method, '/api/v1' . $path, ['Origin' => Helpers::ORIGIN] + $cookie, $body, $ip));
$addr = static fn (string $phone, bool $gift = false): array => ['type' => 'Home', 'name' => 'Ravi Kumar', 'phone' => $phone, 'house' => '12-3', 'street' => 'Road No. 2', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'] + ($gift ? ['isGift' => true] : []);
$lastCode = static function () use ($smsFile): string {
    preg_match_all('/otp=(\d{6})/', (string) @file_get_contents($smsFile), $m);
    return (string) end($m[1]);
};
$acct = static fn (int $id): array => $pdo->query('SELECT mobile, mobile_verified_at FROM shop_customers WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
$giftOf = static fn (int $id): array => array_map('intval', $pdo->query('SELECT is_gift FROM shop_customer_addresses WHERE customer_id = ' . $id . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));

// [label, number typed] for a buyer whose account number is +919800000001..: same = that number, changed = edit to another, new = a new address with a new number
foreach ([false, true] as $sms) {
    foreach ([false, true] as $gift) {
        $tag = ($sms ? 'SMS on' : 'SMS off') . ', gift ' . ($gift ? 'on' : 'off');
        $t->test($tag . ': same / changed / new number', function () use ($t, $sms, $gift, $build, $buyer, $call, $addr, $lastCode, $acct, $giftOf): void {
            $k = 11 + ($sms ? 2 : 0) + ($gift ? 1 : 0);
            $own = '98000000' . $k;
            [$id, $cookie] = $buyer('+91' . $own, true, $sms && $gift);
            $app = $build($sms);
            $needsCode = $sms && !$gift;
            foreach (['same' => $own, 'new' => '97000000' . $k] as $case => $number) {
                $r = $call($app, 'POST', '/addresses', $cookie, $addr($number, $gift));
                if ($needsCode) {
                    $t->same([422, 'otp-required'], [$r->status(), $r->decoded()['code'] ?? null], "$case: a code first");
                    $t->same(200, $call($app, 'POST', '/numbers/otp/request', $cookie, ['phone' => $number])->status(), "$case: code sent");
                    $t->same(200, $call($app, 'POST', '/numbers/otp/verify', $cookie, ['phone' => $number, 'code' => $lastCode()])->status(), "$case: code accepted");
                    $r = $call($app, 'POST', '/addresses', $cookie, $addr($number, $gift));
                }
                $t->same(201, $r->status(), "$case: saved " . $r->body());
                $t->same($gift, $r->decoded()['address']['isGift'] ?? false, "$case: isGift in the reply");
            }
            $a = $acct($id);
            $t->same('+91' . $own, $a['mobile'], 'a delivery number never changes the account number');
            $t->same($needsCode || ($sms && $gift), $a['mobile_verified_at'] !== null, 'the account number is verified only by its own code (SMS on, not a gift)');
            // changed: edit the first address to a third number
            $addrId = (string) $GLOBALS['pdo']->query('SELECT MIN(id) FROM shop_customer_addresses WHERE customer_id = ' . $id)->fetchColumn();
            $changed = '96000000' . $k;
            $r = $call($app, 'PUT', '/addresses/' . $addrId, $cookie, $addr($changed, $gift));
            if ($needsCode) {
                $t->same(422, $r->status(), 'changed: a code first');
                $call($app, 'POST', '/numbers/otp/request', $cookie, ['phone' => $changed]);
                $call($app, 'POST', '/numbers/otp/verify', $cookie, ['phone' => $changed, 'code' => $lastCode()]);
                $r = $call($app, 'PUT', '/addresses/' . $addrId, $cookie, $addr($changed, $gift));
            }
            $t->same(200, $r->status(), 'changed: saved ' . $r->body());
            $t->same($gift ? [1, 1] : [0, 0], $giftOf($id), 'is_gift stored');
            $t->same('+91' . $own, $acct($id)['mobile'], 'still the account number');
        });
    }
}

$t->test('gift: refused for a buyer with no verified email or mobile; a bad receiver number is refused', function () use ($t, $build, $buyer, $call, $addr): void {
    [, $cookie] = $buyer(null, false);
    $r = $call($build(true), 'POST', '/addresses', $cookie, $addr('9123456789', true));
    $t->same([422, AddressController::GIFT_NEEDS_VERIFIED], [$r->status(), $r->decoded()['message'] ?? null], $r->body());
    $r = $call($build(false), 'POST', '/addresses', $cookie, $addr('9123456789', true));
    $t->same(422, $r->status(), 'SMS off too');
    [, $ok] = $buyer(null, false, false);
    $GLOBALS['pdo']->exec("UPDATE shop_customers SET mobile = '+919555500001', mobile_verified_at = UTC_TIMESTAMP(3) WHERE id = (SELECT id FROM (SELECT MAX(id) id FROM shop_customers) x)");
    $t->same(201, $call($build(true), 'POST', '/addresses', $ok, $addr('9123456789', true))->status(), 'a verified mobile is enough');
    $t->same(422, $call($build(true), 'POST', '/addresses', $ok, $addr('5123456789', true))->status(), 'a receiver number must start 6-9');
});

$t->test('wrong code: refused, nothing verified, the address still waits', function () use ($t, $build, $buyer, $call, $addr, $lastCode): void {
    [, $cookie] = $buyer('+919811111111');
    $app = $build(true);
    $call($app, 'POST', '/numbers/otp/request', $cookie, ['phone' => '9811111111']);
    $wrong = $lastCode() === '000000' ? '111111' : '000000';
    $t->same(400, $call($app, 'POST', '/numbers/otp/verify', $cookie, ['phone' => '9811111111', 'code' => $wrong])->status());
    $t->same(422, $call($app, 'POST', '/addresses', $cookie, $addr('9811111111'))->status());
});

$t->test('the number code shares the sign-in code limit (otp_ip)', function () use ($t, $build, $buyer, $call): void {
    [, $cookie] = $buyer(null);
    $app = $build(true, ['otp_ip' => 2, 'otp_verify' => 100000]);
    $ip = '198.51.100.77';
    $t->same(200, $call($app, 'POST', '/numbers/otp/request', $cookie, ['phone' => '9822222221'], $ip)->status());
    $t->same(200, $call($app, 'POST', '/numbers/otp/request', $cookie, ['phone' => '9822222222'], $ip)->status());
    $t->same(429, $call($app, 'POST', '/numbers/otp/request', $cookie, ['phone' => '9822222223'], $ip)->status(), 'the third is limited');
    $t->same(429, $call($app, 'POST', '/auth/otp/request', [], ['mobile' => '9822222224'], $ip)->status(), 'and so is a sign-in code from the same address');
});

$t->test('order: is_gift copied from the address, read back, and sent to the ERP; COD is refused for a gift', function () use ($t, $pdo, $clock): void {
    $id = (int) $pdo->query('SELECT MIN(customer_id) FROM shop_customer_addresses WHERE is_gift = 1')->fetchColumn();
    $repo = new OrderRepo($pdo, $clock);
    $saved = $repo->create(['orderNo' => 'PFGIFT1', 'customerId' => $id, 'key' => 'gift-key-1', 'itemsTotalPaise' => 100000, 'taxPaise' => 0, 'totalPaise' => 100000,
        'shipTo' => ['name' => 'Ravi Kumar', 'phone' => '9123456789', 'house' => '1', 'street' => 'MG Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081', 'isGift' => true],
        'items' => [['sku' => 'MOCK-SAR-001', 'name' => 'Saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 0]]]);
    $t->same(1, (int) $pdo->query("SELECT is_gift FROM shop_orders WHERE order_no = 'PFGIFT1'")->fetchColumn());
    $t->same(true, $saved['order']->shipTo['isGift'] ?? null, 'read back');
    $src = (string) file_get_contents(dirname(__DIR__) . '/app/Erp/ErpClient.php') . file_get_contents(dirname(__DIR__) . '/app/Payments/PaymentService.php');
    $t->contains("'is_gift' => (\$order['isGift'] ?? false) ? 1 : 0", $src, 'ERP payload field');
    $t->contains("'isGift' => \$order->shipTo['isGift'] ?? false", $src, 'passed from the stored order');
    $refused = false;
    try {
        PaymentService::assertMethodAllowed('COD', true);
    } catch (\Pratyangi\Http\ApiException) {
        $refused = true;
    }
    $t->ok($refused, 'COD + gift refused');
    PaymentService::assertMethodAllowed('COD', false);
    PaymentService::assertMethodAllowed('RAZORPAY', true);
    $t->ok(true, 'COD without gift and online with gift pass');
});
exit($t->finish());
