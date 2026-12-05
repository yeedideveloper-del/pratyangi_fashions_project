<?php
declare(strict_types=1);

// NEEDS MySQL (see tests/lib/DbGuard.php). Run: tools\run_db.ps1 -Only db_privacy_test
// FIX1: sign-up consent (Terms + Privacy + 18+) on email, Google and mobile sign-up, stored with version and time in shop_terms_acceptance;
// Account > Privacy: download my data (JSON) and delete my account (email code; orders kept, anonymised); the 'privacy' rate limit;
// the session cookie is Secure on https requests outside production too.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/GoogleFake.php';

use Pratyangi\Auth\GoogleVerifier;
use Pratyangi\Auth\PrivacyService;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Mail\Mailer;
use Pratyangi\Sms\SmsGateway;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
foreach (['shop_consent_log', 'shop_verified_numbers', 'shop_customer_identities'] as $table) {
    $pdo->exec("DELETE FROM `{$table}`"); // fixed names: tables DbGuard::clean does not empty
}
$t = new TestCase('db_privacy_test');
$clock = new FixedClock((float) (intdiv(time(), 86400) * 86400 + 43200));
$mailbox = new class implements Mailer {
    /** @var list<array{to:string,subject:string,text:string}> */
    public array $sent = [];
    public function isAvailable(): bool
    {
        return true;
    }
    public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'text' => $text];
    }
    public function code(string $to): string
    {
        foreach (array_reverse($this->sent) as $m) {
            if ($m['to'] === $to && preg_match('/Your code is (\d{6})/', $m['text'], $x) === 1) {
                return $x[1];
            }
        }
        return '';
    }
};
$phone = new class implements SmsGateway {
    /** @var array<string,string> */
    public array $codes = [];
    public function sendOtp(string $mobile, string $code): void
    {
        $this->codes[$mobile] = $code;
    }
};
$google = new GoogleFake();
$config = Helpers::config(['OTP_PEPPER' => str_repeat('P', 48), 'SMS_ENABLED' => 'true', 'SMS_MODE' => 'log', 'SMS_LOG_PATH' => Helpers::tempDir('pf_priv_') . '/sms.log', 'GOOGLE_CLIENT_ID' => GoogleFake::CLIENT_ID]);
$verifier = new GoogleVerifier(GoogleFake::CLIENT_ID, $google->source(), new FixedClock((float) time())); // the fake signs tokens for the real time
$app = Helpers::app($config, $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, $mailbox, static fn (): \PDO => $pdo, ['otp_ip' => 1000, 'otp_verify' => 1000, 'signup' => 1000, 'google' => 1000], $phone, $verifier);
$n = 0;
$call = static function (string $method, string $path, ?array $body = null, string $cookie = '', string $ip = '') use ($app, &$n): Response {
    $n++;
    return $app->handle(Helpers::request($method, '/api/v1' . $path, ['Origin' => Helpers::ORIGIN] + ($cookie !== '' ? ['Cookie' => $cookie] : []), $body, $ip !== '' ? $ip : '198.51.100.' . ($n % 250 + 1)));
};
$cookieOf = static function (Response $r): string {
    foreach ($r->cookies() as $line) {
        if (str_starts_with($line, 'pf_session=')) {
            return explode(';', $line)[0];
        }
    }
    return '';
};
$rows = static function (string $email) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT a.doc, a.version, a.adult, a.accepted_at, a.ip_hash FROM shop_terms_acceptance a JOIN shop_customers c ON c.id = a.customer_id WHERE c.email = ? ORDER BY a.id');
    $stmt->execute([$email]);
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
};
$count = static function (string $sql, array $args) use ($pdo): int {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return (int) $stmt->fetchColumn();
};

$t->test('email sign-up: refused without both boxes (nothing saved); with them, one Terms and one Privacy row with version, time, 18+ and an IP fingerprint', function () use ($t, $call, $rows, $count): void {
    foreach ([[], ['acceptTerms' => true], ['adult' => true], ['acceptTerms' => 'yes', 'adult' => true], ['acceptTerms' => true, 'adult' => false]] as $flags) {
        $r = $call('POST', '/auth/signup', $flags + ['name' => 'No Boxes', 'email' => 'noboxes@example.com', 'password' => 'Saree2026']);
        $t->same([400, 'consent_required', 'terms'], [$r->status(), $r->decoded()['code'] ?? null, $r->decoded()['field'] ?? null], json_encode($flags));
    }
    $t->same(0, $count('SELECT COUNT(*) FROM shop_customers WHERE email = ?', ['noboxes@example.com']), 'no account was made');
    $r = $call('POST', '/auth/signup', Helpers::CONSENT + ['name' => 'Boxes Ticked', 'email' => 'ticked@example.com', 'password' => 'Saree2026']);
    $t->same(201, $r->status());
    $got = $rows('ticked@example.com');
    $t->same(['terms', 'privacy'], array_column($got, 'doc'));
    $t->same(['1.1', '1.1'], array_column($got, 'version'), 'POLICY_VERSION default');
    $t->same([1, 1], array_map('intval', array_column($got, 'adult')));
    $t->ok($got[0]['accepted_at'] !== null && strlen((string) $got[0]['ip_hash']) === 64 && !str_contains((string) $got[0]['ip_hash'], '198.51'), 'time and a fingerprint, never the raw IP');
});

$t->test('Google: a NEW account without the boxes is refused (nothing made); with them it is made and recorded; that account signs in later without boxes', function () use ($t, $call, $google, $rows, $count): void {
    $token = $google->token(['sub' => 'priv-google-1', 'email' => 'gnew@example.com']);
    $r = $call('POST', '/auth/google', ['credential' => $token]);
    $t->same([400, 'consent_required'], [$r->status(), $r->decoded()['code'] ?? null]);
    $t->same(0, $count('SELECT COUNT(*) FROM shop_customers WHERE email = ?', ['gnew@example.com']));
    $t->same(200, $call('POST', '/auth/google', Helpers::CONSENT + ['credential' => $token])->status());
    $t->same(['terms', 'privacy'], array_column($rows('gnew@example.com'), 'doc'));
    $t->same(200, $call('POST', '/auth/google', ['credential' => $token])->status(), 'existing account: no boxes needed');
    $t->same(2, count($rows('gnew@example.com')), 'no second set of rows');
    $t->same(2, $count("SELECT COUNT(*) FROM shop_terms_acceptance a JOIN shop_customers c ON c.id = a.customer_id WHERE c.email = ? AND a.method = 'google'", ['gnew@example.com']), "SF19: method 'google'");
});

$t->test('mobile sign-up: verify without the boxes is refused and does NOT use up the code; with them the same code creates the account and records it', function () use ($t, $call, $phone, $count, $pdo): void {
    $t->same(200, $call('POST', '/auth/otp/signup/request', ['mobile' => '9810000555'])->status());
    $code = $phone->codes['+919810000555'] ?? '';
    $r = $call('POST', '/auth/otp/signup/verify', ['mobile' => '9810000555', 'code' => $code]);
    $t->same([400, 'consent_required'], [$r->status(), $r->decoded()['code'] ?? null]);
    $t->same(201, $call('POST', '/auth/otp/signup/verify', Helpers::CONSENT + ['name' => 'Test Customer'] + ['mobile' => '9810000555', 'code' => $code])->status());
    $t->same(2, $count('SELECT COUNT(*) FROM shop_terms_acceptance a JOIN shop_customers c ON c.id = a.customer_id WHERE c.mobile = ?', ['+919810000555']));
});

$t->test('POLICY_VERSION is the version stored', function () use ($t, $pdo, $clock, $mailbox, $rows): void {
    $other = Helpers::app(Helpers::config(['OTP_PEPPER' => str_repeat('P', 48), 'POLICY_VERSION' => '2027-01-15']), $clock, null, null, $mailbox, static fn (): \PDO => $pdo);
    $other->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Version Two', 'email' => 'v2@example.com', 'password' => 'Saree2026']));
    $t->same(['2027-01-15', '2027-01-15'], array_column($rows('v2@example.com'), 'version'));
});

// one buyer with an address, an offer choice and an order, for the export and the delete
$buyer = $cookieOf($call('POST', '/auth/signup', Helpers::CONSENT + ['name' => 'Priya Buyer', 'email' => 'priya@example.com', 'password' => 'Saree2026']));
$buyerId = $count('SELECT id FROM shop_customers WHERE email = ?', ['priya@example.com']);
$pdo->prepare('INSERT INTO shop_customer_addresses (customer_id, recipient_name, phone, house, street, city, state, pincode) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$buyerId, 'Priya Buyer', '9810000777', '12 Lotus Lane', 'MG Road', 'Hyderabad', 'Telangana', '500001']);
$call('PUT', '/consent', ['email' => true, 'source' => 'account'], $buyer);
$pdo->prepare("INSERT INTO shop_orders (order_no, customer_id, idempotency_key, status, items_total_paise, tax_paise, total_paise, ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode) VALUES (?, ?, ?, 'PLACED', 500000, 25000, 525000, 'Priya Buyer', '9810000777', '12 Lotus Lane', 'MG Road', 'Hyderabad', 'Telangana', '500001')")
    ->execute(['PFPRIV1', $buyerId, 'priv-key-1']);

$t->test('download my data: one JSON file with profile, addresses, consents, acceptances and orders; no password hash; signed-out is 401', function () use ($t, $call, $buyer): void {
    $r = $call('GET', '/account/export', null, $buyer);
    $t->same(200, $r->status());
    $t->contains('attachment; filename="pratyangi-my-data.json"', (string) $r->header('Content-Disposition'));
    $t->same('no-store', $r->header('Cache-Control'));
    $d = $r->decoded();
    $t->same('priya@example.com', $d['profile']['email'] ?? null);
    $t->same([1, 1, 2, 1], [count($d['addresses'] ?? []), count($d['consents'] ?? []), count($d['acceptances'] ?? []), count($d['orders'] ?? [])]);
    $t->same('PFPRIV1', $d['orders'][0]['order_no'] ?? null);
    $t->ok(!str_contains($r->body(), 'password_hash') && !str_contains($r->body(), '$argon') && !str_contains($r->body(), '$2y$'), 'no password hash');
    $t->same(401, $call('GET', '/account/export')->status());
});

$t->test('delete my account: code to the email; a wrong code changes nothing; the right one empties the account, keeps the order anonymised, ends sessions and sends one email', function () use ($t, $call, $buyer, $buyerId, $mailbox, $pdo, $count): void {
    $r = $call('POST', '/account/delete/confirm', ['code' => '123456'], $buyer);
    $t->same([400, 'Tap "Email me a code" first, then enter the new code.'], [$r->status(), $r->decoded()['message'] ?? null], 'SF19: no code asked for yet');
    $r = $call('POST', '/account/delete/request', [], $buyer);
    $t->same(200, $r->status());
    $code = $mailbox->code('priya@example.com');
    $pdo->exec("UPDATE shop_verification_codes SET expires_at = expires_at - INTERVAL 2 DAY WHERE purpose = 'account_delete' AND customer_id = " . $buyerId);
    $r = $call('POST', '/account/delete/confirm', ['code' => $code], $buyer);
    $t->same([400, 'This code has expired. Tap "Resend code" for a new one.'], [$r->status(), $r->decoded()['message'] ?? null], 'SF19: expired code says so');
    $pdo->exec("UPDATE shop_verification_codes SET expires_at = expires_at + INTERVAL 2 DAY WHERE purpose = 'account_delete' AND customer_id = " . $buyerId);
    $t->ok($code !== '' && array_filter($mailbox->sent, static fn (array $m): bool => str_contains($m['subject'], 'account deletion code')) !== [], 'deletion code mailed');
    $t->same(400, $call('POST', '/account/delete/confirm', ['code' => $code === '000000' ? '111111' : '000000'], $buyer)->status());
    $t->same('Priya Buyer', (string) $pdo->query('SELECT name FROM shop_customers WHERE id = ' . $buyerId)->fetchColumn(), 'nothing changed yet');
    $r = $call('POST', '/account/delete/confirm', ['code' => $code], $buyer);
    $t->same(204, $r->status());
    $t->ok(str_starts_with($r->cookies()[0] ?? '', 'pf_session=;'), 'cookie cleared');
    $c = $pdo->query('SELECT name, email, mobile, password_hash FROM shop_customers WHERE id = ' . $buyerId)->fetch(\PDO::FETCH_ASSOC);
    $t->same(['name' => PrivacyService::GONE_NAME, 'email' => null, 'mobile' => null, 'password_hash' => null], $c);
    foreach (['shop_customer_addresses', 'shop_sessions', 'shop_consent_log', 'shop_customer_identities'] as $table) {
        $t->same(0, $count("SELECT COUNT(*) FROM `{$table}` WHERE customer_id = ?", [$buyerId]), $table . ' emptied');
    }
    $o = $pdo->query("SELECT ship_name, ship_phone, ship_house, ship_street, ship_city, ship_pincode, total_paise FROM shop_orders WHERE order_no = 'PFPRIV1'")->fetch(\PDO::FETCH_ASSOC);
    $o['total_paise'] = (int) $o['total_paise'];
    $t->same(['ship_name' => 'Deleted customer', 'ship_phone' => '0000000000', 'ship_house' => 'Removed on request', 'ship_street' => 'Removed on request', 'ship_city' => 'Hyderabad', 'ship_pincode' => '500001', 'total_paise' => 525000], $o, 'order kept, name/phone/street replaced, city/pincode kept for GST');
    $t->same(1, count(array_filter($mailbox->sent, static fn (array $m): bool => $m['to'] === 'priya@example.com' && str_contains($m['subject'], 'account was deleted'))), 'one confirmation email');
    $t->same(401, $call('GET', '/auth/me', null, $buyer)->status(), 'the old cookie is dead');
    $t->same(401, $call('POST', '/auth/login', ['email' => 'priya@example.com', 'password' => 'Saree2026'])->status(), 'cannot sign in again');
});

$t->test('FIX2 6b: a mobile-only account: SMS off = "Email grievance@..." (no 400, no code); SMS on = code by SMS to its mobile, then deleted', function () use ($t, $call, $phone, $pdo, $clock, $mailbox, $count, $app): void {
    $signup = static function (string $mobile) use ($call, $phone): string {
        $call('POST', '/auth/otp/signup/request', ['mobile' => $mobile]);
        $cookie = '';
        foreach ($call('POST', '/auth/otp/signup/verify', Helpers::CONSENT + ['name' => 'Test Customer'] + ['mobile' => $mobile, 'code' => $phone->codes['+91' . $mobile] ?? ''])->cookies() as $line) {
            $cookie = str_starts_with($line, 'pf_session=') ? explode(';', $line)[0] : $cookie;
        }
        return $cookie;
    };
    $cookie = $signup('9810000556');
    $t->ok($cookie !== '', 'mobile account made');
    // the same account seen by a shop with SMS_ENABLED=false
    $off = Helpers::app(Helpers::config(['OTP_PEPPER' => str_repeat('P', 48), 'SMS_ENABLED' => 'false']), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, $mailbox, static fn (): \PDO => $pdo, [], $phone);
    $offCall = static fn (string $path, array $body) => $off->handle(Helpers::request('POST', '/api/v1' . $path, ['Origin' => Helpers::ORIGIN, 'Cookie' => $cookie], $body, '198.51.100.201'));
    $before = count($phone->codes);
    $r = $offCall('/account/delete/request', []);
    $t->same([200, PrivacyService::EMAIL_US, true], [$r->status(), $r->decoded()['message'] ?? null, $r->decoded()['manual'] ?? null]);
    $t->same('Email grievance@pratyangi.com to delete', PrivacyService::EMAIL_US);
    $t->same($before, count($phone->codes), 'no SMS sent');
    $t->same(400, $offCall('/account/delete/confirm', ['code' => '123456'])->status(), 'nothing to confirm with SMS off');
    $page = $off->handle(Helpers::request('GET', '/account/privacy', ['Cookie' => $cookie]))->body();
    $t->contains('<a href="mailto:grievance@pratyangi.com?subject=Delete%20my%20account">Email grievance@pratyangi.com to delete</a>', $page);
    $t->ok(!str_contains($page, 'data-pf="delete-send"'), 'no code button with SMS off');

    // SMS on: the page offers an SMS code; the code goes to the account mobile through the same code service
    $onPage = $app->handle(Helpers::request('GET', '/account/privacy', ['Cookie' => $cookie]));
    $t->contains('Text me a code</button>', $onPage->body());
    $t->contains('Code sent to +919810000556', $onPage->body());
    unset($phone->codes['+919810000556']);
    $r = $call('POST', '/account/delete/request', [], $cookie);
    $t->same([200, 'mobile'], [$r->status(), $r->decoded()['channel'] ?? null]);
    $code = $phone->codes['+919810000556'] ?? '';
    $t->ok(preg_match('/^\d{6}$/', $code) === 1, 'a code by SMS');
    $t->same(400, $call('POST', '/account/delete/confirm', ['code' => $code === '000000' ? '111111' : '000000'], $cookie)->status(), 'a wrong code deletes nothing');
    $mails = count($mailbox->sent);
    $t->same(204, $call('POST', '/account/delete/confirm', ['code' => $code], $cookie)->status());
    $t->same(0, $count('SELECT COUNT(*) FROM shop_customers WHERE mobile = ?', ['+919810000556']), 'mobile removed from the account');
    $t->same($mails, count($mailbox->sent), 'no email to send to');
    $t->same(401, $call('GET', '/auth/me', null, $cookie)->status(), 'signed out');
});

$t->test("rate limit 'privacy': 5 downloads per hour per client address, the 6th is 429", function () use ($t, $call, $cookieOf): void {
    $cookie = $cookieOf($call('POST', '/auth/signup', Helpers::CONSENT + ['name' => 'Limit Check', 'email' => 'limit@example.com', 'password' => 'Saree2026']));
    $codes = [];
    for ($i = 0; $i < 6; $i++) {
        $codes[] = $call('GET', '/account/export', null, $cookie, '192.0.2.77')->status();
    }
    $t->same([200, 200, 200, 200, 200, 429], $codes);
});

$t->test('session cookie: Secure on an https request outside production, not on plain http', function () use ($t, $app, $cookieOf): void {
    $body = json_encode(Helpers::CONSENT + ['name' => 'Https Check', 'email' => 'https1@example.com', 'password' => 'Saree2026']);
    $https = $app->handle(new Request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN, 'Content-Type' => 'application/json'], $body, '198.51.100.200', false, true));
    $t->contains('; Secure', $https->cookies()[0] ?? '');
    $body = json_encode(Helpers::CONSENT + ['name' => 'Http Check', 'email' => 'http1@example.com', 'password' => 'Saree2026']);
    $http = $app->handle(new Request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN, 'Content-Type' => 'application/json'], $body, '198.51.100.201'));
    $t->ok(!str_contains($http->cookies()[0] ?? '', 'Secure'), 'no Secure on http');
});

exit($t->finish());
