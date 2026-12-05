<?php
declare(strict_types=1);

// FIX2 item 6: every mobile-code flow with SMS_ENABLED=true and SMS_MODE=http, the shop built by App::create (as on the server) and the
// SMS provider replaced by the local fake (tests/fake_sms/router.php on 127.0.0.1). No real SMS. Flows: sign-up, sign-in, add a mobile,
// password reset by mobile, delivery-number check (address verify). Each code is read from the fake's request log, as the phone would.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/FakeSms.php';

use Pratyangi\App;

$t = new TestCase('db_sms_flow_test');
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$pdo->exec('DELETE FROM shop_verified_numbers');
$fake = new FakeSms();
$fake->start();
$logDir = Tmp::dir('pf_smsflow_');
$app = App::create(Helpers::config([
    'DB_HOST' => getenv('PF_TEST_DB_HOST') ?: '127.0.0.1', 'DB_PORT' => (string) getenv('PF_TEST_DB_PORT'), 'DB_NAME' => (string) getenv('PF_TEST_DB_NAME'),
    'DB_USER' => (string) getenv('PF_TEST_DB_USER'), 'DB_PASS' => (string) getenv('PF_TEST_DB_PASS'), 'LOG_DIR' => $logDir, 'LOG_LEVEL' => 'debug',
    'OTP_PEPPER' => str_repeat('S', 48), 'SMS_ENABLED' => 'true', 'SMS_MODE' => 'http', 'SMS_API_URL' => $fake->url(), 'SMS_USERNAME' => 'shop-user',
    'SMS_APIKEY' => FakeSms::KEY, 'SMS_SENDER_ID' => 'PRATYA', 'SMS_OTP_TEMPLATE_ID' => '1707000000000000001', 'ORDER_OTP' => 'new_number',
]));
$ip = 0;
$call = static function (string $path, array $body, string $cookie = '') use ($app, &$ip): \Pratyangi\Http\Response {
    $ip++;
    return $app->handle(Helpers::request('POST', '/api/v1' . $path, ['Origin' => Helpers::ORIGIN] + ($cookie !== '' ? ['Cookie' => $cookie] : []), $body, '198.51.100.' . $ip));
};
$cookie = static function (\Pratyangi\Http\Response $r): string {
    foreach ($r->cookies() as $line) {
        if (str_starts_with($line, 'pf_session=')) {
            return explode(';', $line)[0];
        }
    }
    return '';
};
// the last code the fake provider was asked to text to this 10-digit number
$code = static function (string $mobile) use ($fake): string {
    foreach (array_reverse($fake->requests()) as $q) {
        if (($q['query']['mobile'] ?? '') === '91' . $mobile && preg_match('/^(\d{6}) is the OTP/', (string) ($q['query']['message'] ?? ''), $m) === 1) {
            return $m[1];
        }
    }
    return '';
};

$t->test('sign-up by mobile: code by SMS, account made', function () use ($t, $call, $cookie, $code): void {
    $t->same(200, $call('/auth/otp/signup/request', ['mobile' => '9820000001'])->status());
    $r = $call('/auth/otp/signup/verify', Helpers::CONSENT + ['name' => 'Test Customer'] + ['mobile' => '9820000001', 'code' => $code('9820000001')]);
    $t->same(true, $r->status() < 300, 'verified: ' . $r->status());
    $t->ok($cookie($r) !== '', 'signed in');
});

$t->test('sign-in by mobile', function () use ($t, $call, $cookie, $code): void {
    $t->same(200, $call('/auth/otp/request', ['mobile' => '9820000001'])->status());
    $r = $call('/auth/otp/verify', ['mobile' => '9820000001', 'code' => $code('9820000001')]);
    $t->same(200, $r->status());
    $t->ok($cookie($r) !== '');
});

$emailCookie = $cookie($call('/auth/signup', Helpers::CONSENT + ['name' => 'Sms Flow', 'email' => 'smsflow@example.com', 'password' => 'Saree2026']));

$t->test('add a mobile to an email account', function () use ($t, $call, $code, $emailCookie, $pdo): void {
    $t->same(200, $call('/auth/mobile/request', ['mobile' => '9820000002'], $emailCookie)->status());
    $t->same(200, $call('/auth/mobile/verify', ['mobile' => '9820000002', 'code' => $code('9820000002')], $emailCookie)->status());
    $t->same('+919820000002', $pdo->query("SELECT mobile FROM shop_customers WHERE email = 'smsflow@example.com'")->fetchColumn());
});

$t->test('password reset by mobile, then sign in with the new password', function () use ($t, $call, $code, $cookie): void {
    $t->same(200, $call('/auth/password/forgot', ['channel' => 'mobile', 'mobile' => '9820000002'])->status());
    $r = $call('/auth/password/reset', ['channel' => 'mobile', 'mobile' => '9820000002', 'code' => $code('9820000002'), 'password' => 'NewSaree2027']);
    $t->same(true, $r->status() < 300, 'reset: ' . $r->status());
    $login = $call('/auth/login', ['email' => 'smsflow@example.com', 'password' => 'NewSaree2027']);
    $t->same(200, $login->status());
    $GLOBALS['afterReset'] = $cookie($login);
});

$t->test('address verify: the delivery number is confirmed by an SMS code and remembered', function () use ($t, $call, $code, $pdo): void {
    $emailCookie = $GLOBALS['afterReset'];
    $t->same(200, $call('/numbers/otp/request', ['mobile' => '9820000003'], $emailCookie)->status());
    $t->same(true, $call('/numbers/otp/verify', ['mobile' => '9820000003', 'code' => $code('9820000003')], $emailCookie)->status() < 300);
    $t->same(1, (int) $pdo->query("SELECT COUNT(*) FROM shop_verified_numbers v JOIN shop_customers c ON c.id = v.customer_id WHERE c.email = 'smsflow@example.com'")->fetchColumn());
});

$t->test('every SMS went to the fake provider with the key, sender and template; no code or full number in the logs', function () use ($t, $fake, $logDir): void {
    $all = $fake->requests();
    $reqs = array_values(array_filter($all, static fn (array $q): bool => str_contains((string) ($q['query']['message'] ?? ''), 'is the OTP')));
    $t->same(5, count($reqs), 'one code SMS per code asked for');
    foreach ($all as $q) { // the other texts (welcome / password changed) use their own approved templates
        $t->ok(in_array($q['query']['templateid'] ?? '', \Pratyangi\Sms\SmsTemplates::IDS, true) && ($q['query']['apikey'] ?? '') === FakeSms::KEY, 'approved template and key');
    }
    foreach ($reqs as $q) {
        $t->same(['/v3/api.php', 'shop-user', 'PRATYA', \Pratyangi\Sms\SmsTemplates::IDS['PF_OTP_V2']],[$q['path'], $q['query']['username'] ?? '', $q['query']['senderid'] ?? '', $q['query']['templateid'] ?? '']);
    }
    $logs = '';
    foreach (glob($logDir . '/*.log') ?: [] as $f) {
        $logs .= file_get_contents($f);
    }
    foreach (['9820000001', '9820000002', '9820000003', FakeSms::KEY] as $secret) {
        $t->ok(!str_contains($logs, $secret), 'not logged: ' . substr($secret, 0, 4) . '…');
    }
    foreach ($reqs as $q) {
        preg_match('/^(\d{6})/', (string) ($q['query']['message'] ?? ''), $m);
        $t->ok(!str_contains($logs, ' ' . ($m[1] ?? 'x') . ' '), 'code not logged');
    }
});

$fake->stop();
DbGuard::clean($pdo);
exit($t->finish());
