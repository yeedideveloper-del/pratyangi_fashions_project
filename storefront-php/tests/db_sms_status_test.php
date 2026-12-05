<?php
declare(strict_types=1);

// SMS-FIX-1 + SMS-FIX-2: the cron path (App::syncRecentOrders, no session) pulls the ERP status and sends the status SMS. "Sent" is recorded
// ONLY after the real HttpSmsGateway accepted the text: here it talks to the local fake provider (tests/fake_sms), never a real SMS.
// Covers: Log gateway / SMS off -> nothing recorded (retried once Http works), provider failure -> retry, max 3 tries, no duplicate,
// Out for delivery -> no SMS, Delivered -> one PF_DELIVERED, SMS_STATUS_SINCE cutoff + missing key, --dry-run writes nothing.
// NEEDS MySQL 3399 (*_test): tools\run_db.ps1 -Only db_sms_status_test.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';
require __DIR__ . '/lib/FakeSms.php';
require __DIR__ . '/lib/FakeRazorpay.php';

use Pratyangi\App;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Sms\HttpSmsGateway;
use Pratyangi\Sms\LogSmsGateway;
use Pratyangi\Sms\SmsTemplates;
use Pratyangi\Support\Logger;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_sms_status_test');
$erp = new FakeErp();
$sms = new FakeSms();
try {
    $erp->start();
    $sms->start();
    $clock = new FixedClock((float) time());
    $mailer = new class implements \Pratyangi\Mail\Mailer {
        public function isAvailable(): bool { return true; }
        public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void {}
    };
    $logged = [];
    $logger = new Logger('debug', static function (string $l) use (&$logged): void { $logged[] = $l; });
    $dir = Helpers::tempDir('pf_smsfix_');
    $yesterday = (new DateTimeImmutable('@' . (int) $clock->now()))->setTimezone(new DateTimeZone('Asia/Kolkata'))->modify('-1 day')->format('Y-m-d');
    $app = static fn ($gw, ?array $extra = null): App => new App(Helpers::config(array_merge(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY,
        'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500', 'APP_ENV' => 'test', 'SMS_ENABLED' => 'true', 'SMS_MODE' => 'log', 'SMS_LOG_PATH' => $dir . '/sms.log',
        'PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_FakeKeyId123', 'RAZORPAY_KEY_SECRET' => 'fake-razorpay-secret-for-tests-only',
        'RAZORPAY_WEBHOOK_SECRET' => 'fake-webhook-secret-for-tests-only-0123'], $extra ?? ['SMS_STATUS_SINCE' => $yesterday])),
        $logger, $clock, static fn (): \PDO => $pdo, $mailer, new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY),
        new DbRateLimitStore(static fn (): \PDO => $pdo), [], null, $gw, new FakeRazorpay());
    $http = new HttpSmsGateway($sms->url(), 'shop-user', FakeSms::KEY, 'PRTYFN', 3); // the real gateway, the fake provider
    $good = $app($http);
    $logApp = $app(new LogSmsGateway($dir . '/sms.log', $clock));
    $offApp = $app($http, ['SMS_ENABLED' => 'false', 'SMS_STATUS_SINCE' => $yesterday]);
    $noKey = $app($http, []);
    $pdo->prepare('INSERT INTO shop_customers (name, email, created_at, updated_at) VALUES (?, ?, NOW(3), NOW(3))')->execute(['Sms Buyer', 'sms@example.com']);
    $cust = (int) $pdo->lastInsertId();
    $repo = new \Pratyangi\Orders\OrderRepo($pdo, $clock);
    $order = static function (string $no, string $phone) use ($repo, $pdo, $cust): int {
        $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 100000, 'taxPaise' => 4762, 'totalPaise' => 100000,
            'shipTo' => ['name' => 'Sms Buyer', 'phone' => $phone, 'house' => '1', 'street' => 'Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
            'items' => [['sku' => 'S-1', 'name' => 'Test saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 4762]]])['order']->id;
        $pdo->prepare("UPDATE shop_orders SET status = 'PLACED' WHERE id = ?")->execute([$id]);
        return $id;
    };
    // the fake ERP's answer; $at = the step's date in its history (none = no date, the order's created date is used)
    $track = static fn (string $label, string $awb = 'AWB12345', ?string $at = null): int => (int) file_put_contents($erp->dir . '/track.json', json_encode(['status_label' => $label, 'awb' => $awb,
        'courier' => 'Test Courier', 'tracking_url' => '', 'history' => $at === null ? [] : [['status' => $label, 'at' => $at]]]));
    $calls = static fn (string $tpl): int => count(array_filter($sms->requests(), static fn (array $r): bool => str_contains((string) $r['raw'], SmsTemplates::IDS[$tpl])));
    $keys = static fn (string $no): array => $pdo->query("SELECT event_key FROM shop_mail_events WHERE event_key LIKE " . $pdo->quote('sms\_%:' . $no . '%') . ' ORDER BY event_key')->fetchAll(\PDO::FETCH_COLUMN);
    $run = static function (App $a) use ($clock): array { $clock->advance(61); return $a->syncRecentOrders(); }; // past the 60 s ERP cache
    $hasLog = static function (string $s) use (&$logged): bool { return (bool) array_filter($logged, static fn (string $l): bool => str_contains($l, $s)); };

    $no1 = 'PF-SMS1'; $id1 = $order($no1, '9876543210');
    $t->test('Log gateway -> nothing sent, nothing recorded, one masked log line', function () use ($t, $track, $run, $logApp, $keys, $calls, $no1, &$logged): void {
        $track('Shipped');
        $logged = [];
        $run($logApp);
        $t->same([], $keys($no1), 'no sent record, no try');
        $t->same(0, $calls('PF_SHIPPED'), 'provider not called');
        $lines = array_values(array_filter($logged, static fn (string $l): bool => str_contains($l, 'order sms not sent (SMS off or log mode)')));
        $t->same(1, count($lines), 'one line');
        $t->ok(str_contains($lines[0], '+91******3210') && !str_contains(implode("\n", $logged), '9876543210'), 'phone masked');
    });
    $t->test('SMS_ENABLED false -> nothing recorded', function () use ($t, $run, $offApp, $keys, $calls, $no1): void {
        $run($offApp);
        $t->same([], $keys($no1), 'no record');
        $t->same(0, $calls('PF_SHIPPED'), 'provider not called');
    });
    $t->test('provider fails -> no "sent" record, try 1 counted', function () use ($t, $sms, $run, $good, $keys, $no1): void {
        $sms->flag('fail');
        $c = $run($good);
        $sms->flag('fail', false);
        $t->same(['checked' => 1, 'sms_sent' => 0, 'errors' => 0], $c, 'counts');
        $t->same(['sms_shipped:' . $no1 . '#try1'], $keys($no1), 'only the try mark');
    });
    $t->test('next cron run (no session, Http works) -> one PF_SHIPPED recorded', function () use ($t, $run, $good, $keys, $calls, $no1, $sms): void {
        $c = $run($good);
        $t->same(1, $c['sms_sent'], 'one sms counted');
        $t->same(2, $calls('PF_SHIPPED'), 'provider called twice in all (failed + accepted)');
        $reqs = $sms->requests(); $last = end($reqs)['raw'];
        $t->ok(str_contains(urldecode((string) $last), 'AWB12345') && str_contains(urldecode((string) $last), $no1), 'order + AWB in the text');
        $t->same(['sms_shipped:' . $no1, 'sms_shipped:' . $no1 . '#try1', 'sms_shipped:' . $no1 . '#try2'], $keys($no1), 'sent recorded after success');
    });
    $t->test('second run -> no duplicate', function () use ($t, $run, $good, $calls): void {
        $t->same(0, $run($good)['sms_sent'], 'no sms counted');
        $t->same(2, $calls('PF_SHIPPED'), 'no new provider call');
    });
    $t->test('Out for delivery -> no SMS', function () use ($t, $track, $run, $good, $calls, $pdo, $id1): void {
        $track('Out for delivery');
        $run($good);
        $t->same('out', $pdo->query('SELECT shipment_status FROM shop_orders WHERE id = ' . $id1)->fetchColumn(), 'status out');
        $t->same(0, $calls('PF_OUT_DELIVERY'), 'no PF_OUT_DELIVERY');
    });
    $t->test('Delivered -> one PF_DELIVERED, then the order leaves the cron list', function () use ($t, $track, $run, $good, $calls): void {
        $track('Delivered');
        $run($good);
        $t->same(1, $calls('PF_DELIVERED'), 'one PF_DELIVERED');
        $t->same(0, $run($good)['checked'], 'delivered order not checked again');
    });
    $t->test('3 failed tries -> stops, logged once, no 4th try', function () use ($t, $order, $track, $sms, $run, $good, $keys, $calls, &$logged): void {
        $no2 = 'PF-SMS2';
        $order($no2, '9876500002');
        $track('Shipped', 'AWB67890'); // awb is UNIQUE per order
        $logged = [];
        $sms->flag('fail');
        foreach ([1, 2, 3] as $i) {
            $run($good);
        }
        $sms->flag('fail', false);
        $run($good); // the provider works again, but 3 tries are used up
        $t->same(['sms_shipped:' . $no2 . '#try1', 'sms_shipped:' . $no2 . '#try2', 'sms_shipped:' . $no2 . '#try3'], $keys($no2), 'three tries, no sent record');
        $t->same(5, $calls('PF_SHIPPED'), '3 more (failed) calls, none after');
        $t->same(1, count(array_filter($logged, static fn (string $l): bool => str_contains($l, 'order sms gave up after 3 tries'))), 'gave up logged once');
    });
    $t->test('ERP down -> counted as an error, the run goes on', function () use ($t, $erp, $run, $good): void {
        @unlink($erp->dir . '/track.json'); // the fake ERP answers 404
        $c = $run($good);
        $t->same(['checked' => 1, 'errors' => 2], ['checked' => $c['checked'], 'errors' => $c['errors']], 'counts (+1: the SMS-WIRE-2 return check of delivered PF-SMS1 also meets the down ERP)');
    });
    $t->test('SMS_STATUS_SINCE: a step dated before it -> no SMS, nothing recorded', function () use ($t, $order, $track, $run, $good, $keys, $calls, $pdo): void {
        $no3 = 'PF-SMS3';
        $id3 = $order($no3, '9876500003');
        $track('Shipped', 'AWB33333', '2026-01-05T10:00:00+05:30');
        $before = $calls('PF_SHIPPED');
        $run($good);
        $t->same('shipped', $pdo->query('SELECT shipment_status FROM shop_orders WHERE id = ' . $id3)->fetchColumn(), 'status still saved');
        $t->same([], $keys($no3), 'no record');
        $t->same($before, $calls('PF_SHIPPED'), 'provider not called');
    });
    $t->test('SMS_STATUS_SINCE missing -> nothing sent, warning logged', function () use ($t, $order, $track, $run, $noKey, $keys, $calls, $hasLog, &$logged): void {
        $no4 = 'PF-SMS4';
        $order($no4, '9876500004');
        $track('Shipped', 'AWB44444');
        $logged = [];
        $before = $calls('PF_SHIPPED');
        $run($noKey);
        $t->same([], $keys($no4), 'no record');
        $t->same($before, $calls('PF_SHIPPED'), 'provider not called');
        $t->ok($hasLog('SMS_STATUS_SINCE is not set'), 'warning logged');
    });
    $t->test('dry run: lists orders, writes nothing, sends nothing, no phones', function () use ($t, $good, $pdo, $sms, $clock, $track): void {
        $track('Shipped', 'AWB44444'); // PF-SMS4 would now send with the key set
        $snap = static fn (): string => md5(json_encode([$pdo->query('SELECT * FROM shop_orders ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC), $pdo->query('SELECT event_key FROM shop_mail_events ORDER BY event_key')->fetchAll(\PDO::FETCH_COLUMN)]));
        $before = [$snap(), count($sms->requests())];
        $clock->advance(61);
        $rows = $good->dryRunRecentOrders();
        $t->same($before, [$snap(), count($sms->requests())], 'no DB write, no SMS');
        $byNo = array_column($rows, null, 'orderNo');
        $t->same(['orderNo' => 'PF-SMS4', 'erp' => 'Shipped', 'would' => 'PF_SHIPPED', 'sent' => 'no'], $byNo['PF-SMS4'] ?? null, 'PF-SMS4 would send');
        $t->same('none (3 tries used)', $byNo['PF-SMS2']['would'] ?? null, 'PF-SMS2 tries used');
        $t->ok(!str_contains(json_encode($rows), '98765'), 'no phone numbers');
    });

    // ---- SMS-WIRE-1b: PF_CANCEL_REFUND from the Razorpay refund webhook only
    @unlink($erp->dir . '/track.json'); // the cron's ERP pull answers 404 from here on: no status SMS mixes into these checks
    $paid = static function (string $no) use ($order, $repo, $pdo): string {
        $id = $order($no, '9876500010');
        $pdo->prepare("UPDATE shop_orders SET status = 'PAYMENT_PENDING' WHERE id = ?")->execute([$id]); // markPaid takes a pending order
        $repo->setRazorpayOrder($id, 'order_' . $no, 'test');
        $repo->markPaid($id, 'order_' . $no, 'pay_' . $no, 100000);
        $pdo->prepare("UPDATE shop_orders SET status = 'PLACED', erp_order_id = ? WHERE id = ?")->execute([5000 + $id, $id]);
        return 'order_' . $no;
    };
    // a Razorpay refund event; $refund = this refund's paise (refund entity), $total = payment.amount_refunded so far
    $hook = static fn (App $a, string $name, string $rzp, int $refund = 100000, int $total = 100000): string => $a->paymentService()->webhook(['event' => $name, 'payload' => [
        'payment' => ['entity' => ['id' => 'pay_x' . $rzp, 'order_id' => $rzp, 'amount' => 100000, 'amount_refunded' => $total, 'refund_status' => $total >= 100000 ? 'full' : 'partial']],
        'refund' => ['entity' => ['id' => 'rfnd_' . $rzp, 'amount' => $refund]]]]);
    $cancelCalls = static fn (): int => $calls('PF_CANCEL_REFUND');
    $t->test('refund.processed, full, ERP cancelled -> one PF_CANCEL_REFUND with the refund amount', function () use ($t, $paid, $hook, $good, $cancelCalls, $sms, $keys): void {
        $before = $cancelCalls();
        $hook($good, 'refund.processed', $paid('PF-CAN1'));
        $t->same($before + 1, $cancelCalls(), 'one SMS');
        $reqs = $sms->requests();
        $t->ok(str_contains(urldecode((string) end($reqs)['raw']), 'Rs.1000 '), 'amount from the refund (Rs.1000)');
        $t->same(['sms_cancel_refund:PF-CAN1', 'sms_cancel_refund:PF-CAN1#try1'], $keys('PF-CAN1'), 'sent recorded');
    });
    $t->test('duplicate webhook -> still one', function () use ($t, $hook, $good, $cancelCalls): void {
        $before = $cancelCalls();
        $hook($good, 'refund.processed', 'order_PF-CAN1');
        $t->same($before, $cancelCalls(), 'no second SMS');
    });
    $t->test('refund.created -> none', function () use ($t, $paid, $hook, $good, $cancelCalls, $keys): void {
        $before = $cancelCalls();
        $hook($good, 'refund.created', $paid('PF-CAN2'));
        $t->same([$before, []], [$cancelCalls(), $keys('PF-CAN2')], 'no SMS, no record');
    });
    $t->test('refund of a packed / dispatched order (a return) -> none, reason logged', function () use ($t, $paid, $hook, $good, $cancelCalls, $erp, $hasLog, &$logged): void {
        $erp->flag('cancel_409');
        $logged = [];
        $before = $cancelCalls();
        $hook($good, 'refund.processed', $paid('PF-CAN3'));
        $erp->flag('cancel_409', false);
        $t->same($before, $cancelCalls(), 'no SMS');
        $t->ok($hasLog('not a cancelled order (ERP: erp-manual)'), 'reason logged');
    });
    $t->test('PF_REFUND (out of stock) already sent -> none', function () use ($t, $paid, $hook, $good, $cancelCalls, $pdo): void {
        $rzp = $paid('PF-CAN4');
        $pdo->exec("INSERT INTO shop_mail_events (event_key) VALUES ('sms_refund_oos:PF-CAN4')");
        $before = $cancelCalls();
        $hook($good, 'refund.processed', $rzp);
        $t->same($before, $cancelCalls(), 'no SMS');
    });
    $t->test('partial refund -> none, logged', function () use ($t, $paid, $hook, $good, $cancelCalls, $hasLog, &$logged): void {
        $logged = [];
        $before = $cancelCalls();
        $hook($good, 'refund.processed', $paid('PF-CAN5'), 40000, 40000);
        $t->same($before, $cancelCalls(), 'no SMS');
        $t->ok($hasLog('partial refund') || $hasLog('not a cancelled order (ERP: ignored)'), 'reason logged');
    });
    $t->test('provider fails -> no record; the cron retries -> one SMS', function () use ($t, $paid, $hook, $good, $cancelCalls, $sms, $keys, $run): void {
        $sms->flag('fail');
        $hook($good, 'refund.processed', $paid('PF-CAN6'));
        $sms->flag('fail', false);
        $t->same(['sms_cancel_refund:PF-CAN6#try1'], $keys('PF-CAN6'), 'only the try mark');
        $rows = array_column($good->dryRunRecentOrders(), 'would', 'orderNo');
        $t->same('PF_CANCEL_REFUND (retry)', $rows['PF-CAN6'] ?? null, 'dry run shows the retry');
        $before = $cancelCalls();
        $run($good);
        $t->same($before + 1, $cancelCalls(), 'sent on the cron run');
        $t->same(['sms_cancel_refund:PF-CAN6', 'sms_cancel_refund:PF-CAN6#try1', 'sms_cancel_refund:PF-CAN6#try2'], $keys('PF-CAN6'), 'recorded after success');
        $run($good);
        $t->same($before + 1, $cancelCalls(), 'not again');
    });
    $t->test('refund before SMS_STATUS_SINCE -> none', function () use ($t, $paid, $hook, $app, $http, $cancelCalls, $keys, $clock): void {
        $tomorrow = (new DateTimeImmutable('@' . (int) $clock->now()))->setTimezone(new DateTimeZone('Asia/Kolkata'))->modify('+1 day')->format('Y-m-d');
        $before = $cancelCalls();
        $hook($app($http, ['SMS_STATUS_SINCE' => $tomorrow]), 'refund.processed', $paid('PF-CAN7'));
        $t->same([$before, []], [$cancelCalls(), $keys('PF-CAN7')], 'no SMS, no record');
    });
} finally {
    $erp->stop();
    $sms->stop();
}
exit($t->finish());
