<?php
declare(strict_types=1);

// SMS-BIS-1: PF_BACK_IN_STOCK2 to "Notify me" mobile sign-ups when a catalogue refresh sees their product/colour back in stock, through the real
// HttpSmsGateway against the local fake provider (tests/fake_sms). No real SMS. NEEDS MySQL 3399: tools\run_db.ps1 -Only db_sms_bis_test.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeSms.php';

use Pratyangi\App;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Sms\HttpSmsGateway;
use Pratyangi\Sms\SmsTemplates;
use Pratyangi\Support\Logger;
use Pratyangi\Web\CatalogLinks;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_sms_bis_test');
$sms = new FakeSms();
try {
    $sms->start();
    $mailbox = new class implements \Pratyangi\Mail\Mailer {
        public array $sent = [];
        public function isAvailable(): bool { return true; }
        public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void { $this->sent[] = $to; }
    };
    $app = static fn (string $enabled, string $mode, bool $http = true): App => new App(Helpers::config(['APP_ENV' => 'test', 'SMS_ENABLED' => $enabled, 'SMS_MODE' => 'log',
        'SMS_LOG_PATH' => Helpers::tempDir('pf_bis_') . '/sms.log', 'OTP_PEPPER' => str_repeat('B', 48)]),
        new Logger('debug', static function (string $l): void {}), new FixedClock((float) time()), static fn (): \PDO => $pdo, $mailbox,
        new \Pratyangi\Erp\MockErp(__DIR__ . '/fixtures/mock_erp.json'), new DbRateLimitStore(static fn (): \PDO => $pdo), [], null,
        $mode === 'log' ? new \Pratyangi\Sms\LogSmsGateway(Helpers::tempDir('pf_bis_') . '/sms.log', new FixedClock((float) time())) : ($http ? new HttpSmsGateway($sms->url(), 'shop-user', FakeSms::KEY, 'PRTYFN', 3) : null));
    $on = $app('true', 'http');
    $p = static fn (int $red, int $blue): array => ['sku' => 'BIS-1', 'name' => 'Banarasi Silk Saree', 'availableQuantity' => $red + $blue,
        'colours' => [['id' => 7, 'name' => 'Red', 'available' => $red], ['id' => 8, 'name' => 'Blue', 'available' => $blue]]];
    $old = [$p(0, 0)];
    $restock = [$p(3, 0)]; // only colour 7 is back
    $calls = static fn (): int => count(array_filter($sms->requests(), static fn (array $r): bool => str_contains((string) $r['raw'], SmsTemplates::IDS['PF_BACK_IN_STOCK2'])));
    $add = static function (?string $email, ?string $mobile, string $sku, int $cid) use ($pdo): int {
        $pdo->prepare('INSERT INTO shop_stock_alerts (email, mobile, sku, colour_id) VALUES (?, ?, ?, ?)')->execute([$email, $mobile, $sku, $cid]);
        return (int) $pdo->lastInsertId();
    };
    $done = static fn (int $id): bool => $pdo->query('SELECT notified_at FROM shop_stock_alerts WHERE id = ' . $id)->fetchColumn() !== null;

    $t->test('text: the rendered SMS equals the DLT sample character for character', function () use ($t): void {
        $t->same("Hi, Banarasi Silk Saree you asked us to notify you about is back in stock at Pratyangi Fashions. View: https://pratyangi.com/p/A1B2C3\n- Pratyangi Fashions",
            SmsTemplates::render('PF_BACK_IN_STOCK2', ['product' => 'Banarasi Silk Saree', 'url' => 'https://pratyangi.com/p/A1B2C3']));
    });

    $t->test('SMS off / log mode / no gateway: nothing sent, nothing recorded, row stays pending', function () use ($t, $app, $add, $old, $restock, $calls, $done, $pdo): void {
        $id = $add(null, '+919876500001', 'BIS-1', 7);
        foreach ([$app('false', 'http'), $app('true', 'log'), $app('true', 'http', false)] as $a) {
            $a->backInStock()->onRefresh($old, $restock);
        }
        $t->same(0, $calls());
        $t->ok(!$done($id), 'still pending');
        $t->same(0, (int) $pdo->query("SELECT COUNT(*) FROM shop_mail_events WHERE event_key LIKE 'sms_bis:%'")->fetchColumn(), 'no claim recorded');
        $pdo->exec('DELETE FROM shop_stock_alerts');
    });

    $t->test('email + SMS both, once each; the SMS holds the short product link; a second refresh sends nothing', function () use ($t, $on, $add, $old, $restock, $calls, $done, $mailbox, $sms): void {
        $m = $add(null, '+919876500002', 'BIS-1', 7);
        $e = $add('fan@example.com', null, 'BIS-1', 7);
        $on->backInStock()->onRefresh($old, $restock);
        $t->same(1, $calls());
        $t->same(['fan@example.com'], $mailbox->sent);
        $t->ok($done($m) && $done($e), 'both marked');
        $raw = (string) $sms->requests()[0]['raw'];
        $t->contains(rawurlencode('https://pratyangi.com/p/' . CatalogLinks::shortCode('BIS-1', 7)), $raw, 'short link with the colour, no tracking params');
        $t->ok(!str_contains($raw, 'utm'), 'no utm');
        $on->backInStock()->onRefresh($restock, $restock);
        $t->same(1, $calls(), 'not twice');
        $t->same(1, count($mailbox->sent));
    });

    $t->test('wrong colour / other product: nothing sent', function () use ($t, $on, $add, $old, $restock, $calls, $done): void {
        $before = $calls();
        $blue = $add(null, '+919876500003', 'BIS-1', 8);
        $other = $add(null, '+919876500004', 'OTHER-9', 0);
        $on->backInStock()->onRefresh($old, $restock);
        $t->same($before, $calls());
        $t->ok(!$done($blue) && !$done($other), 'both still pending');
    });

    $t->test('dry run lists the pending in-stock mobile sign-up (masked), not the wrong colour', function () use ($t, $on, $add, $pdo): void {
        $pdo->exec('DELETE FROM shop_stock_alerts');
        $id = $add(null, '+919876500005', 'BIS-1', 7);
        $add(null, '+919876500006', 'BIS-1', 8);
        $lines = $on->backInStock()->dryRunSms([['sku' => 'BIS-1', 'name' => 'x', 'colours' => [['id' => 7, 'name' => 'Red', 'available' => 2], ['id' => 8, 'name' => 'Blue', 'available' => 0]]]]);
        $t->same(1, count($lines));
        $t->contains('alert ' . $id . ' |', $lines[0]);
        $t->ok(!str_contains($lines[0], '9876500005'), 'number masked');
        $pdo->exec('DELETE FROM shop_stock_alerts');
    });

    $t->test('gateway fails: row stays pending, next refresh retries and sends once; re-arm texts again', function () use ($t, $on, $add, $old, $restock, $calls, $done, $sms, $pdo): void {
        $id = $add(null, '+919876500007', 'BIS-1', 7);
        $before = $calls();
        $sms->flag('fail');
        $on->backInStock()->onRefresh($old, $restock);
        $sms->flag('fail', false);
        $t->ok(!$done($id), 'not marked after failure');
        $on->backInStock()->onRefresh($restock, $restock);
        $t->ok($done($id), 'marked after success');
        $t->same(2, $calls() - $before, 'one failed try + one retry');
        $t->same(1, (int) $pdo->query("SELECT COUNT(*) FROM shop_mail_events WHERE event_key = 'sms_bis:" . $id . "'")->fetchColumn());
        // sold out, then "Notify me" again = re-armed: the next restock texts again
        $on->backInStock()->subscribe(null, '+919876500007', $p = ['sku' => 'BIS-1', 'name' => 'Banarasi Silk Saree', 'colours' => [['id' => 7, 'name' => 'Red', 'available' => 0]]], 7);
        $n = $calls();
        $on->backInStock()->onRefresh($old, $restock);
        $t->same($n + 1, $calls(), 're-armed row texted again');
    });

    $t->test('3 failed tries = gives up (no 4th call)', function () use ($t, $on, $add, $old, $restock, $calls, $done, $sms): void {
        $id = $add(null, '+919876500008', 'BIS-1', 7);
        $sms->flag('fail');
        $before = count($sms->requests());
        foreach ([1, 2, 3, 4] as $_) {
            $on->backInStock()->onRefresh($old, $restock);
        }
        $sms->flag('fail', false);
        $on->backInStock()->onRefresh($old, $restock);
        $t->same(3, count($sms->requests()) - $before, '3 tries, then never again');
        $t->ok(!$done($id), 'never marked sent');
    });
    $t->test('BIS-1b cron: runBackInStock texts a pending sign-up whose colour is in stock in the catalogue (mock ERP Maroon 101), once', function () use ($t, $on, $add, $calls, $done, $pdo): void {
        $pdo->exec('DELETE FROM shop_stock_alerts');
        $id = $add(null, '+919876500009', 'MOCK-SAR-001', 101);
        $gold = $add(null, '+919876500010', 'MOCK-SAR-001', 102); // sold out: nothing
        $n = $calls();
        $on->runBackInStock();
        $on->runBackInStock();
        $t->same($n + 1, $calls());
        $t->ok($done($id) && !$done($gold));
    });
} finally {
    $sms->stop();
    DbGuard::clean($pdo);
}
exit($t->finish());
