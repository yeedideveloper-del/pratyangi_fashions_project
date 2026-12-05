<?php
declare(strict_types=1);

// COD-1: cash on delivery. Through the App with the fake ERP (tests/fake_erp), the fake courier (tests/lib/FakeShiprocket.php), the fake
// Razorpay and the local fake SMS provider. No real ERP, Shiprocket, Razorpay or SMS. Covers: the visibility matrix of the option on
// Review & Place Order, the OTP gate, order create (ERP payload), ERP down (refused + ERP cancel queued), gift refused, over the max,
// fee on / off, every Razorpay path skipping COD orders, PF_CANCEL_NOPAY, delivered = paid, the Shiprocket booking as COD.
// NEEDS MySQL 3399 (*_test): tools\run_db.ps1 -Only db_cod_test.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';
require __DIR__ . '/lib/FakeSms.php';
require __DIR__ . '/lib/FakeRazorpay.php';
require __DIR__ . '/lib/FakeShiprocket.php';

use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Http\Response;
use Pratyangi\Orders\OrderRepo;
use Pratyangi\Orders\StoredOrder;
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
$t = new TestCase('db_cod_test');
$erp = new FakeErp();
$sms = new FakeSms();
try {
    $erp->start();
    $sms->start();
    $erp->flag('stock_ok');
    $clock = new FixedClock((float) (intdiv(time(), 86400) * 86400 + 43200));
    $logger = new Logger('silent');
    $rzp = new FakeRazorpay();
    $courier = new FakeShiprocket();
    $courier->pins['500081'] = ['serviceable' => true, 'prepaid' => true, 'city' => 'Hyderabad', 'state' => 'Telangana', 'days' => 3, 'cod' => true];
    $courier->pins['500082'] = ['serviceable' => true, 'prepaid' => true, 'city' => 'Hyderabad', 'state' => 'Telangana', 'days' => 3]; // prepaid only
    $yesterday = (new DateTimeImmutable('@' . (int) $clock->now()))->setTimezone(new DateTimeZone('Asia/Kolkata'))->modify('-1 day')->format('Y-m-d');
    $base = ['ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500',
        'PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_FakeKeyId123', 'RAZORPAY_KEY_SECRET' => 'fake-razorpay-secret-for-tests-only',
        'RAZORPAY_WEBHOOK_SECRET' => 'fake-webhook-secret-for-tests-only-0123', 'SMS_ENABLED' => 'true', 'SMS_MODE' => 'http', 'SMS_API_URL' => $sms->url(), 'SMS_USERNAME' => 'shop-user',
        'SMS_APIKEY' => FakeSms::KEY, 'SMS_SENDER_ID' => 'PRTYFN', 'OTP_PEPPER' => str_repeat('p', 40), 'COD_ENABLED' => 'true', 'SMS_STATUS_SINCE' => $yesterday];
    $gw = new HttpSmsGateway($sms->url(), 'shop-user', FakeSms::KEY, 'PRTYFN', 3);
    $make = static function (array $over = [], ?\Pratyangi\Config $config = null) use ($pdo, $clock, $logger, $erp, $rzp, $courier, $base, $gw): App {
        $config ??= Helpers::config($over + $base);
        $a = new App($config, $logger, $clock, static fn (): \PDO => $pdo, new \Pratyangi\Mail\NullMailer(),
            new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY),
            new DbRateLimitStore(static fn (): \PDO => $pdo), ['payment_order' => 100000, 'payment_verify' => 100000, 'otp_ip' => 100000], null, $gw, $rzp);
        $a->courierForTests = $courier;
        return $a;
    };
    $rates = static function (?array $cod) use ($erp): void { // the ERP's shipping_rates JSON; null = no file (404: defaults, COD off)
        $f = $erp->dir . '/rates.json';
        if ($cod === null) {
            is_file($f) && unlink($f);
            return;
        }
        file_put_contents($f, json_encode(['zones' => ['A' => ['first' => 90, 'extra' => 50], 'B' => ['first' => 90, 'extra' => 60], 'C' => ['first' => 100, 'extra' => 65],
            'D' => ['first' => 110, 'extra' => 70], 'E' => ['first' => 140, 'extra' => 100]], 'freeAbove' => 2000, 'fallback' => 110, 'fallbackDays' => '5-7 days', 'weightKg' => 0.5,
            'box' => ['l' => 22, 'b' => 18, 'h' => 5], 'cod' => $cod]));
    };
    $codOn = ['enabled' => true, 'maxOrder' => 5000, 'feeEnabled' => false, 'fee' => 0];

    $pdo->prepare('INSERT INTO shop_customers (name, email, mobile, mobile_verified_at, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3), NOW(3), NOW(3))')->execute(['Cod Buyer', 'cod@example.com', '+919800000011']);
    $cust = (int) $pdo->lastInsertId();
    $token = Tokens::newToken();
    (new SessionRepo($pdo))->create($cust, Tokens::sha256($token), (float) (time() + 86400), 'TestAgent');
    $cookie = ['Cookie' => 'pf_session=' . $token];
    $addr = static function (string $pin, bool $gift = false) use ($pdo, $cust): int {
        $pdo->prepare("INSERT INTO shop_customer_addresses (customer_id, type, label, recipient_name, phone, house, street, city, state, pincode, is_default, is_gift) VALUES (?, 'Home', '', 'Cod Buyer', '9876543210', '1-2', 'Main Road', 'Hyderabad', 'Telangana', ?, 0, ?)")
            ->execute([$cust, $pin, $gift ? 1 : 0]);
        return (int) $pdo->lastInsertId();
    };
    $home = $addr('500081');
    $prepaidPin = $addr('500082');
    $gift = $addr('500081', true);
    $page = static fn (App $a, int $address): string => $a->handle(Helpers::request('GET', '/checkout/review?address=' . $address, $cookie))->body();
    $hasCod = static fn (string $html): bool => str_contains($html, 'data-pf-cod ');
    $ip = 0;
    $post = static function (App $a, string $path, array $body, array $headers = []) use ($cookie, &$ip): Response {
        $ip++;
        return $a->handle(Helpers::request('POST', '/api/v1' . $path, ['Origin' => Helpers::ORIGIN] + $cookie + $headers, $body, '198.51.100.' . ($ip % 250 + 1)));
    };
    $k = 0;
    $codOrder = static function (App $a, int $address, array $extra = [], ?string $key = null) use ($post, &$k): Response {
        return $post($a, '/orders/cod', $extra + ['addressId' => $address, 'lines' => [['sku' => 'FAKE-1', 'quantity' => 1]]], ['Idempotency-Key' => $key ?? 'cod-key-' . str_pad((string) ++$k, 12, '0', STR_PAD_LEFT)]);
    };
    $proof = static fn () => $pdo->prepare('INSERT INTO shop_verified_numbers (customer_id, mobile, verified_at, otp_passed_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE otp_passed_at = VALUES(otp_passed_at)')
        ->execute([$cust, '9876543210', gmdate('Y-m-d H:i:s', (int) $clock->now()), gmdate('Y-m-d H:i:s', (int) $clock->now())]); // the code was entered (NumberVerification::verify does this)
    $erpOrders = static fn (): array => array_values(array_filter($erp->requests(), static fn (array $r): bool => $r['path'] === '/api/order_create.php'));
    $row = static function (string $sql, array $p = []) use ($pdo): array { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetch(\PDO::FETCH_ASSOC) ?: []; };

    $t->test('visibility matrix: COD shows only when every check passes', function () use ($t, $make, $rates, $codOn, $page, $hasCod, $home, $prepaidPin, $gift, $base, $erp, $clock): void {
        $rates($codOn);
        $t->ok($hasCod($page($make(), $home)), 'all on: shown');
        $t->ok(!$hasCod($page($make(['COD_ENABLED' => 'false']), $home)), 'shop COD_ENABLED=false: hidden');
        $t->ok(!$hasCod($page($make(['SMS_ENABLED' => 'false']), $home)), 'SMS off (no code possible): hidden');
        $t->ok(!$hasCod($page($make(), $gift)), 'gift address: hidden');
        $t->ok(!$hasCod($page($make(), $prepaidPin)), 'pincode without COD courier: hidden');
        $rates(['enabled' => false, 'maxOrder' => 5000, 'feeEnabled' => false, 'fee' => 0]);
        $t->ok(!$hasCod($page($make(), $home)), 'ERP switch off: hidden');
        $rates(null);
        $t->ok(!$hasCod($page($make(), $home)), 'ERP sends no cod block: hidden');
        $rates(['enabled' => true, 'maxOrder' => 'x']);
        $t->ok(!$hasCod($page($make(), $home)), 'ERP block unreadable: hidden');
        // ERP reachable: a copy fetched now, then the ERP goes down for longer than COD_MAX_AGE = hidden (prepaid still works off the old copy)
        $rates($codOn);
        $cfg = Helpers::config($base);
        $t->ok($hasCod($page($make([], $cfg), $home)), 'fresh copy: shown');
        $erp->flag('fail');
        try {
            $clock->advance(120);
            $t->ok($hasCod($page($make([], $cfg), $home)), 'ERP down 2 min (copy 120 s old): still shown');
            $clock->advance(200);
            $t->ok(!$hasCod($page($make([], $cfg), $home)), 'ERP down > 5 min: hidden');
        } finally {
            $erp->flag('fail', false); // later tests need the ERP up
        }
        $t->ok(!str_contains($page($make(['COD_ENABLED' => 'false']), $home), 'Cash on delivery'), 'COD off: no COD wording on the page');
    });

    $rates($codOn);
    $app = $make();
    $t->test('OTP: no code for this order = 422 otp-required, nothing saved, nothing sent to the ERP', function () use ($t, $app, $codOrder, $home, $erpOrders, $row): void {
        $before = count($erpOrders());
        $r = $codOrder($app, $home);
        $t->same(422, $r->status(), 'refused');
        $t->same('otp-required', json_decode($r->body(), true)['code'] ?? null, 'asks for the code');
        $t->same(0, (int) $row("SELECT COUNT(*) c FROM shop_orders WHERE payment_method = 'COD'")['c'], 'no order');
        $t->same($before, count($erpOrders()), 'ERP not called');
    });

    $t->test('order create: COD order placed at once, ERP gets payment_method COD, no Razorpay, the code is used up', function () use ($t, $app, $codOrder, $home, $proof, $erpOrders, $row, $rzp, $cust): void {
        $proof();
        $rzpBefore = $rzp->createCalls;
        $r = $codOrder($app, $home, [], 'cod-key-placed-000001');
        $t->same(201, $r->status(), 'created: ' . $r->body());
        $o = json_decode($r->body(), true)['order'] ?? [];
        $t->same(['COD', 'placed', false], [$o['paymentMethod'] ?? null, $o['status'] ?? null, $o['paid'] ?? null], 'COD, placed, not paid');
        $db = $row('SELECT * FROM shop_orders WHERE order_no = ?', [$o['orderNo'] ?? '']);
        $t->same(['COD', 'PLACED', null, null], [$db['payment_method'], $db['status'], $db['paid_at'], $db['razorpay_order_id']], 'stored');
        $sent = json_decode((string) (array_slice($erpOrders(), -1)[0]["body"] ?? "{}"), true);
        $t->same(['COD', 'COD', '0.00'], [$sent['payment_method'] ?? null, $sent['payment_status'] ?? null, $sent['cod_fee'] ?? null], 'ERP payload');
        $t->same($rzpBefore, $rzp->createCalls, 'no Razorpay order');
        $t->same(['otp_passed_at' => null], $row('SELECT otp_passed_at FROM shop_verified_numbers WHERE customer_id = ?', [$cust]), 'code used up: the next COD order asks again');
        $again = $codOrder($app, $home, [], 'cod-key-placed-000001');
        $t->same([200, $o['orderNo'] ?? ''], [$again->status(), json_decode($again->body(), true)['order']['orderNo'] ?? ''], 'a repeat with the same key = the same order, no new code needed');
    });

    $t->test('gift refused, over the max refused, fee on/off, fee changed', function () use ($t, $make, $rates, $codOn, $codOrder, $home, $gift, $proof, $row, $erpOrders): void {
        $proof();
        $r = $codOrder($make(), $gift);
        $t->same(422, $r->status(), 'gift: 422');
        $t->ok(str_contains($r->body(), 'not available for gift orders'), 'gift message');
        $rates(['enabled' => true, 'maxOrder' => 1000, 'feeEnabled' => false, 'fee' => 0]); // FAKE-1 is 1299.50 + shipping
        $before = count($erpOrders());
        $r = $codOrder($make(), $home);
        $t->same(422, $r->status(), 'over the max: 422');
        $t->ok(str_contains($r->body(), 'up to ₹1,000'), 'says the limit');
        $t->same($before, count($erpOrders()), 'over the max: ERP not called');
        $rates(['enabled' => true, 'maxOrder' => 5000, 'feeEnabled' => true, 'fee' => 49]);
        $r = $codOrder($make(), $home, ['codFeePaise' => 0]);
        $t->same([409, 'cod-fee-changed'], [$r->status(), json_decode($r->body(), true)['code'] ?? null], 'page showed another fee: 409');
        $r = $codOrder($make(), $home, ['codFeePaise' => 4900]);
        $t->same(201, $r->status(), 'fee on: placed ' . $r->body());
        $o = json_decode($r->body(), true)['order'] ?? [];
        $db = $row('SELECT total_paise, cod_fee_paise, shipping_paise, items_total_paise FROM shop_orders WHERE order_no = ?', [$o['orderNo'] ?? '']);
        $t->same([4900, (int) $db['items_total_paise'] + (int) $db['shipping_paise'] + 4900], [(int) $db['cod_fee_paise'], (int) $db['total_paise']], 'fee stored and inside the total');
        $t->same('49.00', json_decode((string) (array_slice($erpOrders(), -1)[0]["body"] ?? "{}"), true)['cod_fee'] ?? null, 'fee sent to the ERP');
        $t->same(49.0, (float) ($o['codFee'] ?? 0), 'fee in the order DTO');
        $proof();
        $rates($codOn);
        $o = json_decode($codOrder($make(), $home)->body(), true)['order'] ?? [];
        $t->same(0, (int) $row('SELECT cod_fee_paise FROM shop_orders WHERE order_no = ?', [$o['orderNo'] ?? ''])['cod_fee_paise'], 'fee off: 0');
        $t->ok(!isset($o['codFee']), 'fee off: no codFee in the DTO');
    });

    $t->test('ERP down: refused honestly, order closed, ERP cancel queued; unknown at the ERP = done', function () use ($t, $make, $codOrder, $home, $proof, $erp, $row, $rzp): void {
        $proof();
        $erp->flag('order_down');
        $r = $codOrder($make(), $home);
        $erp->flag('order_down', false);
        $t->same([503, 'cod-unavailable'], [$r->status(), json_decode($r->body(), true)['code'] ?? null], '503');
        $t->ok(str_contains($r->body(), 'Nothing was ordered'), 'honest message');
        $db = $row("SELECT * FROM shop_orders WHERE payment_method = 'COD' ORDER BY id DESC LIMIT 1");
        $t->same(['PAYMENT_EXPIRED', 'cod-erp-down', 'PENDING'], [$db['status'], $db['failure_code'], $db['erp_cancel']], 'closed + cancel queued');
        $erp->flag('cancel_unknown');
        $app = $make();
        $counts = $app->paymentService()->recover();
        $erp->flag('cancel_unknown', false);
        $t->same('DONE', $row('SELECT erp_cancel FROM shop_orders WHERE id = ?', [$db['id']])['erp_cancel'], 'ERP never had it: done');
        $t->same(0, $rzp->refundCalls, 'never a Razorpay refund');
        $sent = json_decode((string) (array_values(array_filter($erp->requests(), static fn (array $q): bool => $q['path'] === '/api/order_cancel.php'))[0]['body'] ?? '{}'), true);
        $t->same(false, $sent['refunded'] ?? null, 'cancel says refunded=false for COD');
    });

    $t->test('every Razorpay path skips COD orders', function () use ($t, $make, $pdo, $clock, $cust, $rzp, $erp, $erpOrders, $row, $sms): void {
        $repo = new OrderRepo($pdo, $clock);
        $mk = static function (string $no, string $status, array $set = []) use ($repo, $pdo, $cust): int {
            $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 100000, 'taxPaise' => 4762, 'totalPaise' => 100000,
                'shipTo' => ['name' => 'Cod Buyer', 'phone' => '9876543210', 'house' => '1', 'street' => 'Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
                'items' => [['sku' => 'FAKE-1', 'name' => 'Test saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 4762]], 'paymentMethod' => 'COD', 'codFeePaise' => 0])['order']->id;
            $pdo->prepare('UPDATE shop_orders SET status = ?, created_at = ? WHERE id = ?')->execute([$status, gmdate('Y-m-d H:i:s', 1700000000), $id]);
            foreach ($set as $col => $v) {
                $pdo->prepare("UPDATE shop_orders SET $col = ? WHERE id = ?")->execute([$v, $id]);
            }
            return $id;
        };
        $pending = $mk('PF-CODP1', 'PAYMENT_PENDING', ['razorpay_order_id' => 'order_CODFAKE0001']); // even with a Razorpay id
        $placing = $mk('PF-CODP2', 'PAID_PLACING', ['paid_at' => gmdate('Y-m-d H:i:s', 1700000000), 'paid_amount_paise' => 100000]);
        $oos = $mk('PF-CODP3', 'PAID_NOT_FULFILLED', ['failure_code' => 'out-of-stock', 'payment_ref' => 'pay_CODFAKE00000001']);
        $pdo->prepare('INSERT INTO shop_razorpay_orders (order_id, razorpay_order_id, amount_paise, key_tag, created_at) VALUES (?, ?, 100000, ?, NOW(3))')->execute([$pending, 'order_CODFAKE0001', 'test']);
        $app = $make();
        $svc = $app->paymentService();
        $rzpBefore = [$rzp->fetchPaymentCalls, $rzp->refundCalls];
        $erpBefore = count($erpOrders());
        $counts = $svc->recover();
        $t->same('PAYMENT_PENDING', $row('SELECT status FROM shop_orders WHERE id = ?', [$pending])['status'], 'payment-expiry job: COD pending untouched');
        $t->same($erpBefore, count($erpOrders()), 'stale placing: no ERP retry for COD');
        $t->same($rzpBefore, [$rzp->fetchPaymentCalls, $rzp->refundCalls], 'recover_payments: Razorpay never asked or refunded for COD');
        $t->same('skipped', $svc->autoRefund((new OrderRepo($pdo, $clock))->findById($oos)), 'out-of-stock auto refund: skipped');
        $t->same(0, $rzp->refundCalls, 'no refund');
        $o = (new OrderRepo($pdo, $clock))->findById($placing);
        $t->same('PAID_PLACING', $svc->completeErp($o)->status, 'completeErp: COD not sent as PAID');
        $hook = json_encode(['event' => 'refund.processed', 'payload' => ['payment' => ['entity' => ['id' => 'pay_CODFAKE00000001', 'order_id' => 'order_CODFAKE0001', 'amount' => 100000, 'amount_refunded' => 100000, 'refund_status' => 'full']],
            'refund' => ['entity' => ['amount' => 100000]]]]);
        $r = $app->handle(Helpers::request('POST', '/api/v1/payments/razorpay/webhook', ['X-Razorpay-Signature' => hash_hmac('sha256', $hook, 'fake-webhook-secret-for-tests-only-0123')], $hook));
        $t->same('refund-noted', json_decode($r->body(), true)['outcome'] ?? null, 'refund webhook: COD order not matched');
        $t->same(null, $row('SELECT erp_cancel FROM shop_orders WHERE id = ?', [$pending])['erp_cancel'], 'refund webhook: no ERP cancel');
        // the cancel-SMS retry path: a stray try key for a COD order never sends PF_CANCEL_REFUND
        $paid = $mk('PF-CODP4', 'PLACED', ['paid_at' => gmdate('Y-m-d H:i:s'), 'paid_amount_paise' => 100000, 'shipment_status' => 'delivered']);
        $pdo->prepare('INSERT INTO shop_mail_events (event_key, created_at) VALUES (?, NOW(3))')->execute(['sms_cancel_refund:PF-CODP4#try1']);
        $before = count($sms->requests());
        $app->syncRecentOrders();
        $t->same(0, count(array_filter(array_slice($sms->requests(), $before), static fn (array $q): bool => str_contains((string) $q['raw'], SmsTemplates::IDS['PF_CANCEL_REFUND']))), 'cancel SMS retry: none for COD');
    });

    $t->test('status sync: Cancelled COD = one PF_CANCEL_NOPAY; Delivered COD = paid (invoice opens)', function () use ($t, $make, $pdo, $clock, $cust, $erp, $sms, $row): void {
        $repo = new OrderRepo($pdo, $clock);
        $mk = static function (string $no) use ($repo, $pdo, $cust, $clock): int {
            $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 100000, 'taxPaise' => 4762, 'totalPaise' => 100000,
                'shipTo' => ['name' => 'Cod Buyer', 'phone' => '9876543210', 'house' => '1', 'street' => 'Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
                'items' => [['sku' => 'FAKE-1', 'name' => 'Test saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 4762]], 'paymentMethod' => 'COD'])['order']->id;
            $pdo->prepare("UPDATE shop_orders SET status = 'PLACED', created_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', (int) $clock->now()), $id]);
            return $id;
        };
        $nopay = static fn (): int => count(array_filter($sms->requests(), static fn (array $q): bool => str_contains((string) $q['raw'], SmsTemplates::IDS['PF_CANCEL_NOPAY'])));
        $pdo->exec("UPDATE shop_orders SET shipment_status = 'cancelled' WHERE payment_method = 'COD' AND status = 'PLACED' AND shipment_status IS NULL"); // earlier tests' orders: out of the way
        $c = $mk('PF-CODC1');
        file_put_contents($erp->dir . '/track.json', json_encode(['status_label' => 'Cancelled', 'awb' => '', 'courier' => '', 'tracking_url' => '', 'history' => []]));
        $pdo->exec("DELETE FROM shop_mail_events WHERE event_key LIKE 'sms\\_cancel\\_nopay:%' AND event_key NOT LIKE '%PF-CODC1%'");
        $before = $nopay();
        $clock->advance(61);
        $make()->syncRecentOrders();
        $clock->advance(61);
        $make()->syncRecentOrders();
        $t->same(1, $nopay() - $before - (int) $row("SELECT COUNT(*) c FROM shop_mail_events WHERE event_key LIKE 'sms\\_cancel\\_nopay:%' AND event_key NOT LIKE '%#try%' AND event_key <> 'sms_cancel_nopay:PF-CODC1'")['c'], 'PF_CANCEL_NOPAY once for PF-CODC1');
        $t->ok($row("SELECT 1 x FROM shop_mail_events WHERE event_key = 'sms_cancel_nopay:PF-CODC1'") !== [], 'recorded as sent');
        $d = $mk('PF-CODD1');
        file_put_contents($erp->dir . '/track.json', json_encode(['status_label' => 'Delivered', 'awb' => 'AWB1', 'courier' => 'X', 'tracking_url' => '', 'history' => []]));
        $clock->advance(61);
        $make()->syncRecentOrders();
        $db = $row('SELECT paid_at, paid_amount_paise, payment_provider FROM shop_orders WHERE id = ?', [$d]);
        $t->ok($db['paid_at'] !== null && (int) $db['paid_amount_paise'] === 100000 && $db['payment_provider'] === 'cod', 'delivered: paid in cash, amount = total');
        $t->same(0, (int) $row("SELECT COUNT(*) c FROM shop_mail_events WHERE event_key = 'sms_cancel_nopay:PF-CODD1'")['c'], 'delivered: no cancel SMS');
    });

    $t->test('Shiprocket booking: COD orders go as COD with the amount, prepaid stays Prepaid', function () use ($t, $make, $pdo, $clock, $cust, $courier): void {
        $repo = new OrderRepo($pdo, $clock);
        $id = $repo->create(['orderNo' => 'PF-CODS1', 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 100000, 'taxPaise' => 4762, 'totalPaise' => 109000, 'shippingPaise' => 9000,
            'shipTo' => ['name' => 'Cod Buyer', 'phone' => '9876543210', 'house' => '1', 'street' => 'Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
            'items' => [['sku' => 'FAKE-1', 'name' => 'Test saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 4762]], 'paymentMethod' => 'COD'])['order']->id;
        $pdo->prepare("UPDATE shop_orders SET status = 'PLACED' WHERE id = ?")->execute([$id]);
        $make()->shipments($courier)?->create($id);
        $b = end($courier->booked) ?: [];
        $t->same(['PF-CODS1', true, 100000, 9000], [$b['orderNo'] ?? null, $b['cod'] ?? null, $b['subTotalPaise'] ?? null, $b['shippingPaise'] ?? null], 'booked as COD, collects sub total + shipping = total');
        // the real client's request body (fake transport, no network)
        $sent = null;
        $client = new \Pratyangi\Shipping\ShiprocketHttpClient('a@b.c', 'pw', '500001', Helpers::tempDir('pf_srtok_') . '/t.json', static fn (): int => 1800000000, 5, 'https://sr.invalid',
            static function (string $m, string $p, ?string $body) use (&$sent): array { if ($p === '/auth/login') { return [200, ['token' => 'tok']]; } $sent = json_decode((string) $body, true); return [200, ['order_id' => 1, 'shipment_id' => 2]]; });
        $client->createShipment($b);
        $t->same('COD', $sent['payment_method'] ?? null, 'Shiprocket body: payment_method COD');
        $client->createShipment(['cod' => false] + $b);
        $t->same('Prepaid', $sent['payment_method'] ?? null, 'prepaid order: Prepaid');
    });
} finally {
    $erp->stop();
    $sms->stop();
}
exit($t->finish());
