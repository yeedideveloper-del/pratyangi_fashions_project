<?php
declare(strict_types=1);

// SMS-WIRE-2: PF_PWD_CHANGED (forgot-password reset, verified mobile only, sent even without SMS_STATUS_SINCE) and PF_RETURN_REJECTED
// (cron, ERP return status REJECTED, once per return, SMS_STATUS_SINCE on the return's request time). The real HttpSmsGateway talks to the
// local fake provider (tests/fake_sms); the ERP is tests/fake_erp. No real SMS. NEEDS MySQL 3399: tools\run_db.ps1 -Only db_sms_wire2_test.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeErp.php';
require __DIR__ . '/lib/FakeSms.php';

use Pratyangi\App;
use Pratyangi\Erp\ErpClient;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Http\Response;
use Pratyangi\Sms\HttpSmsGateway;
use Pratyangi\Sms\SmsTemplates;
use Pratyangi\Support\Logger;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_sms_wire2_test');
$erp = new FakeErp();
$sms = new FakeSms();
try {
    $erp->start();
    $sms->start();
    $clock = new FixedClock((float) time());
    $mailbox = new class implements \Pratyangi\Mail\Mailer {
        public array $sent = [];
        public function isAvailable(): bool { return true; }
        public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void { $this->sent[] = [$to, $text]; }
        public function code(string $to): string
        {
            foreach (array_reverse($this->sent) as [$who, $text]) {
                if ($who === $to && preg_match('/Your code is (\d{6})/', $text, $x) === 1) {
                    return $x[1];
                }
            }
            return '';
        }
    };
    $logged = [];
    $logger = new Logger('debug', static function (string $l) use (&$logged): void { $logged[] = $l; });
    $day = static fn (string $mod): string => (new DateTimeImmutable('@' . (int) $clock->now()))->setTimezone(new DateTimeZone('Asia/Kolkata'))->modify($mod)->format('Y-m-d');
    $loose = ['signup' => 100000, 'login' => 100000, 'verify' => 100000, 'reset' => 100000];
    $http = new HttpSmsGateway($sms->url(), 'shop-user', FakeSms::KEY, 'PRTYFN', 3);
    $app = static fn (array $extra): App => new App(Helpers::config(array_merge(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $erp->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY,
        'ERP_ORDER_KEY' => FakeErp::ORDER_KEY, 'ERP_TIMEOUT_MS' => '500', 'APP_ENV' => 'test', 'SMS_ENABLED' => 'true', 'SMS_MODE' => 'log', 'SMS_LOG_PATH' => Helpers::tempDir('pf_w2_') . '/sms.log',
        'OTP_PEPPER' => str_repeat('W', 48), 'SHOP_PHONE' => '+91 99892 33328', 'SHOP_SUPPORT_EMAIL' => 'info@example.test'], $extra)),
        $logger, $clock, static fn (): \PDO => $pdo, $mailbox, new ErpClient($erp->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 500, null, $logger, FakeErp::ORDER_KEY),
        new DbRateLimitStore(static fn (): \PDO => $pdo), $loose, null, $http);
    $noSince = $app([]);                                         // SMS_STATUS_SINCE missing
    $since = $app(['SMS_STATUS_SINCE' => $day('-1 day')]);
    $calls = static fn (string $tpl): int => count(array_filter($sms->requests(), static fn (array $r): bool => str_contains((string) $r['raw'], SmsTemplates::IDS[$tpl])));
    $lastText = static function () use ($sms): string { $r = $sms->requests(); return urldecode((string) (end($r)['raw'] ?? '')); };
    $keys = static fn (string $like): array => $pdo->query('SELECT event_key FROM shop_mail_events WHERE event_key LIKE ' . $pdo->quote($like) . ' ORDER BY event_key')->fetchAll(\PDO::FETCH_COLUMN);
    $hasLog = static function (string $s) use (&$logged): bool { return (bool) array_filter($logged, static fn (string $l): bool => str_contains($l, $s)); };
    $n = 0;
    $call = static function (App $a, string $method, string $path, ?array $body = null, string $cookie = '') use (&$n): Response {
        $n++;
        return $a->handle(Helpers::request($method, '/api/v1' . $path, ['Origin' => Helpers::ORIGIN] + ($cookie !== '' ? ['Cookie' => $cookie] : []), $body, '198.51.100.' . ($n % 250 + 1)));
    };
    $cookieOf = static function (Response $r): string {
        foreach ($r->cookies() as $line) {
            if (str_starts_with($line, 'pf_session=')) {
                return explode(';', $line)[0];
            }
        }
        return '';
    };
    /** sign up + verify the email; $mobile set = a VERIFIED mobile on the account. @return int customer id */
    $account = static function (App $a, string $email, ?string $mobile) use ($call, $cookieOf, $mailbox, $clock, $pdo): int {
        $cookie = $cookieOf($call($a, 'POST', '/auth/signup', Helpers::CONSENT + ['name' => 'Wire Buyer', 'email' => $email, 'password' => 'Saree2026']));
        $call($a, 'POST', '/auth/email/resend', [], $cookie);
        $call($a, 'POST', '/auth/email/verify', ['code' => $mailbox->code($email)], $cookie);
        $id = (int) $pdo->query('SELECT id FROM shop_customers WHERE email = ' . $pdo->quote($email))->fetchColumn();
        if ($mobile !== null) {
            $pdo->prepare('UPDATE shop_customers SET mobile = ?, mobile_verified_at = NOW(3) WHERE id = ?')->execute([$mobile, $id]);
        }
        $clock->advance(46);
        return $id;
    };
    $reset = static function (App $a, string $email, string $pw) use ($call, $mailbox, $clock): int {
        $clock->advance(61);
        $call($a, 'POST', '/auth/password/forgot', ['email' => $email]);
        return $call($a, 'POST', '/auth/password/reset', ['email' => $email, 'code' => $mailbox->code($email), 'password' => $pw])->status();
    };

    // ---- PF_PWD_CHANGED
    $t->test('sign-up -> no PF_PWD_CHANGED', function () use ($t, $account, $noSince, $calls): void {
        $account($noSince, 'w2.signup@example.com', '+919876500031');
        $t->same(0, $calls('PF_PWD_CHANGED'), 'none on sign-up');
    });
    $t->test('reset, verified mobile, SMS_STATUS_SINCE missing -> one PF_PWD_CHANGED (shop phone + IST time)', function () use ($t, $reset, $noSince, $calls, $lastText): void {
        $t->same(204, $reset($noSince, 'w2.signup@example.com', 'NewSaree2027'), 'reset ok');
        $t->same(1, $calls('PF_PWD_CHANGED'), 'one SMS');
        $txt = $lastText();
        $t->ok(str_contains($txt, 'contact us at 9989233328') && preg_match('/changed on \d{2}-\d{2}-\d{4} \d{2}:\d{2} (AM|PM)\./', $txt) === 1, 'shop phone + time in the text');
    });
    $t->test('reset, mobile NOT verified -> none, reason logged', function () use ($t, $account, $reset, $noSince, $calls, $pdo, $hasLog): void {
        $id = $account($noSince, 'w2.unverified@example.com', null);
        $pdo->prepare('UPDATE shop_customers SET mobile = ? WHERE id = ?')->execute(['+919876500032', $id]); // stored, not verified
        $reset($noSince, 'w2.unverified@example.com', 'NewSaree2027');
        $t->same(1, $calls('PF_PWD_CHANGED'), 'still only the first one');
        $t->ok($hasLog('"reason":"no verified mobile"'), 'reason logged');
    });
    $t->test('provider fails -> no record; the cron retries -> one SMS; same change again -> no duplicate', function () use ($t, $account, $reset, $noSince, $calls, $sms, $keys, $clock): void {
        $id = $account($noSince, 'w2.retry@example.com', '+919876500033');
        $sms->flag('fail');
        $reset($noSince, 'w2.retry@example.com', 'NewSaree2027');
        $sms->flag('fail', false);
        $k = $keys('sms\_pwd\_changed:' . $id . ':%');
        $t->same(1, count($k), 'only the try mark');
        $t->ok(str_ends_with($k[0], '#try1'), 'try 1');
        $before = $calls('PF_PWD_CHANGED');
        $clock->advance(61);
        $noSince->syncRecentOrders();
        $t->same($before + 1, $calls('PF_PWD_CHANGED'), 'sent by the cron');
        $at = (int) explode(':', substr($k[0], 0, -5))[2];
        $noSince->passwordChangedSms($id, $at); // the same change once more
        $noSince->syncRecentOrders();
        $t->same($before + 1, $calls('PF_PWD_CHANGED'), 'no duplicate');
    });

    // ---- PF_RETURN_REJECTED
    $pdo->prepare('INSERT INTO shop_customers (name, email, created_at, updated_at) VALUES (?, ?, NOW(3), NOW(3))')->execute(['Ret Buyer', 'w2.ret@example.com']);
    $cust = (int) $pdo->lastInsertId();
    $repo = new \Pratyangi\Orders\OrderRepo($pdo, $clock);
    $delivered = static function (string $no) use ($repo, $pdo, $cust): void {
        $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 100000, 'taxPaise' => 4762, 'totalPaise' => 100000,
            'shipTo' => ['name' => 'Ret Buyer', 'phone' => '9876500040', 'house' => '1', 'street' => 'Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
            'items' => [['sku' => 'R-1', 'name' => 'Test saree', 'quantity' => 1, 'unitPricePaise' => 100000, 'taxPaise' => 4762]]])['order']->id;
        $pdo->prepare("UPDATE shop_orders SET status = 'PLACED', shipment_status = 'delivered' WHERE id = ?")->execute([$id]);
    };
    $returns = static fn (array $list): int => (int) file_put_contents($erp->dir . '/return_status.json', json_encode(['status' => 200, 'body' => ['ok' => true, 'message' => null,
        'delivered_at' => null, 'can_request' => false, 'items' => [], 'returns' => $list]]));
    $today = (new DateTimeImmutable('@' . (int) $clock->now()))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d H:i:s');
    $delivered('PF-RET1');
    $t->test('return REQUESTED / APPROVED -> none', function () use ($t, $returns, $since, $calls, $today): void {
        $returns([['return_no' => 'RET-PF-RET1-1', 'reason' => 'DAMAGED', 'status' => 'REQUESTED', 'created_at' => $today], ['return_no' => 'RET-PF-RET1-2', 'reason' => 'SIZE', 'status' => 'APPROVED', 'created_at' => $today]]);
        $since->syncRecentOrders();
        $t->same(0, $calls('PF_RETURN_REJECTED'), 'no SMS');
    });
    $t->test('provider fails -> no record; next cron run -> one PF_RETURN_REJECTED; again -> no duplicate', function () use ($t, $returns, $since, $calls, $sms, $keys, $lastText, $today): void {
        $returns([['return_no' => 'RET-PF-RET1-1', 'reason' => 'DAMAGED', 'status' => 'REJECTED', 'created_at' => $today]]);
        $sms->flag('fail');
        $since->syncRecentOrders();
        $sms->flag('fail', false);
        $t->same(['sms_return_rejected:RET-PF-RET1-1#try1'], $keys('sms\_return\_rejected:%'), 'only the try mark');
        $since->syncRecentOrders();
        $t->same(1, $calls('PF_RETURN_REJECTED') - 1, 'one accepted (after the refused one)');
        $t->ok(str_contains($lastText(), 'Return request RET-PF-RET1-1 for your PRATYANGI FASHIONS order PF-RET1 could not be approved. Please call 9989233328'), 'text');
        $since->syncRecentOrders();
        $t->same(2, $calls('PF_RETURN_REJECTED'), 'no duplicate (2 calls = 1 refused + 1 sent)');
    });
    $t->test('return asked before SMS_STATUS_SINCE -> none; key missing -> none', function () use ($t, $delivered, $returns, $since, $noSince, $calls, $keys): void {
        $delivered('PF-RET2');
        $returns([['return_no' => 'RET-PF-RET2-1', 'reason' => 'DAMAGED', 'status' => 'REJECTED', 'created_at' => '2026-01-05 10:00:00']]);
        $before = $calls('PF_RETURN_REJECTED');
        $since->syncRecentOrders();
        $returns([['return_no' => 'RET-PF-RET2-9', 'reason' => 'DAMAGED', 'status' => 'REJECTED', 'created_at' => date('Y-m-d H:i:s')]]);
        $noSince->syncRecentOrders();
        $t->same($before, $calls('PF_RETURN_REJECTED'), 'no SMS');
        $t->same([], array_merge($keys('sms\_return\_rejected:RET-PF-RET2%')), 'nothing recorded');
    });
    $t->test('dry run lists the rejected return, sends and writes nothing', function () use ($t, $delivered, $returns, $since, $sms, $pdo, $today): void {
        $delivered('PF-RET3');
        $returns([['return_no' => 'RET-PF-RET3-1', 'reason' => 'DAMAGED', 'status' => 'REJECTED', 'created_at' => $today]]);
        $snap = static fn (): string => md5(json_encode($pdo->query('SELECT event_key FROM shop_mail_events ORDER BY event_key')->fetchAll(\PDO::FETCH_COLUMN)));
        $before = [$snap(), count($sms->requests())];
        $rows = array_column($since->dryRunRecentOrders(), 'would', 'orderNo');
        $t->same($before, [$snap(), count($sms->requests())], 'nothing written or sent');
        $t->same('PF_RETURN_REJECTED', $rows['PF-RET3 / RET-PF-RET3-1'] ?? null, 'would send');
    });
} finally {
    $erp->stop();
    $sms->stop();
}
exit($t->finish());
