<?php
declare(strict_types=1);

// NEEDS MySQL (see tests/lib/DbGuard.php). Run: tools\run_db.ps1 -Only db_sf19_mobile_test
// SF19: email sign-up with a mobile: saved UNVERIFIED; it never signs in (password or code) until verified; a verified number on another
// account refuses the sign-up; an unverified one moves to the new account; /account shows the tick only when verified, "Verify" only with SMS on.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\Auth\AuthService;
use Pratyangi\Http\DbRateLimitStore;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_sf19_mobile_test');
$limits = ['signup' => 1000, 'login' => 1000, 'login_email' => 1000];
$app = static fn (bool $sms) => Helpers::app(Helpers::config(['OTP_PEPPER' => str_repeat('P', 48), 'SMS_ENABLED' => $sms ? 'true' : 'false', 'SMS_MODE' => 'log', 'SMS_LOG_PATH' => Helpers::tempDir('pf_sf19_') . '/sms.log']), new FixedClock((float) time()), new DbRateLimitStore(static fn (): \PDO => $pdo), null, null, static fn (): \PDO => $pdo, $limits);
$on = $app(true);
$n = 0;
$call = static function (string $method, string $path, ?array $body = null, string $cookie = '') use ($on, &$n) {
    $n++;
    return $on->handle(Helpers::request($method, $path, ['Origin' => Helpers::ORIGIN] + ($cookie !== '' ? ['Cookie' => $cookie] : []), $body, '198.51.100.' . ($n % 250 + 1)));
};
$signup = static fn (string $email, string $mobile) => $call('POST', '/api/v1/auth/signup', Helpers::CONSENT + ['name' => 'Mobile Check', 'email' => $email, 'mobile' => $mobile, 'password' => 'Saree2026']);
$row = static function (string $email) use ($pdo): array {
    $s = $pdo->prepare('SELECT id, mobile, mobile_verified_at FROM shop_customers WHERE email = ?');
    $s->execute([$email]);
    return $s->fetch(\PDO::FETCH_ASSOC) ?: [];
};
$cookie = static fn ($r): string => preg_match('/^(pf_session=[^;]*);/', $r->cookies()[0] ?? '', $m) === 1 ? $m[1] : '';

$t->test('sign-up saves the mobile unverified; a bad number is refused on the mobile field', function () use ($t, $signup, $row): void {
    $r = $signup('a@example.com', '98765 43210');
    $t->same(201, $r->status(), $r->body());
    $t->same(['+919876543210', null], [$row('a@example.com')['mobile'], $row('a@example.com')['mobile_verified_at']]);
    $r = $signup('bad@example.com', '12345');
    $t->same([422, 'mobile'], [$r->status(), $r->decoded()['field'] ?? null], $r->body());
});
$t->test('the site form ("web": true) without a mobile = 422 on mobile; the old API call without it still works', function () use ($t, $call): void {
    $r = $call('POST', '/api/v1/auth/signup', Helpers::CONSENT + ['name' => 'Web Form', 'email' => 'web@example.com', 'password' => 'Saree2026', 'web' => true]);
    $t->same([422, 'mobile'], [$r->status(), $r->decoded()['field'] ?? null], $r->body());
    $t->same(201, $call('POST', '/api/v1/auth/signup', Helpers::CONSENT + ['name' => 'Old Call', 'email' => 'old@example.com', 'password' => 'Saree2026'])->status());
});
$t->test('an unverified mobile + password never signs in; email + password does', function () use ($t, $call): void {
    $t->same(401, $call('POST', '/api/v1/auth/login', ['email' => '9876543210', 'password' => 'Saree2026'])->status());
    $t->same(200, $call('POST', '/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Saree2026'])->status());
});
$t->test('a second sign-up with the same UNVERIFIED number takes it; the first account loses it', function () use ($t, $signup, $row): void {
    $t->same(201, $signup('b@example.com', '+919876543210')->status());
    $t->same(null, $row('a@example.com')['mobile']);
    $t->same('+919876543210', $row('b@example.com')['mobile']);
});
$t->test('once verified: mobile + password signs in; a new sign-up with that number is refused with a clear message', function () use ($t, $call, $signup, $pdo, $row): void {
    $pdo->exec("UPDATE shop_customers SET mobile_verified_at = UTC_TIMESTAMP(3) WHERE email = 'b@example.com'");
    $t->same(200, $call('POST', '/api/v1/auth/login', ['email' => '+91 98765 43210', 'password' => 'Saree2026'])->status());
    $t->same(401, $call('POST', '/api/v1/auth/login', ['email' => '9876543210', 'password' => 'wrong-pass1'])->status());
    $r = $signup('c@example.com', '9876543210');
    $t->same([409, AuthService::MOBILE_TAKEN], [$r->status(), $r->decoded()['message'] ?? null]);
    $t->same([], $row('c@example.com'), 'no account made');
});
$t->test('/account: unverified = no tick, "Verify" only with SMS on; verified = tick, no Verify', function () use ($t, $signup, $cookie, $app, $pdo): void {
    $c = $cookie($signup('d@example.com', '9123456780'));
    $page = static fn (bool $sms): string => $app($sms)->handle(Helpers::request('GET', '/account', ['Cookie' => $c]))->body();
    $b = $page(true);
    $t->contains('+919123456780', $b);
    $t->ok(!str_contains($b, 'pf_mobileOk'), 'no tick when unverified');
    $t->contains('data-pf="link-open">Verify</button>', $b);
    $t->ok(!str_contains($page(false), 'data-pf="link-open">Verify</button>'), 'no Verify with SMS off');
    $pdo->exec("UPDATE shop_customers SET mobile_verified_at = UTC_TIMESTAMP(3) WHERE email = 'd@example.com'");
    $b = $page(true);
    $t->contains('pf_mobileOk', $b);
    $t->ok(!str_contains($b, 'data-pf="link-open">Verify</button>'), 'no Verify when verified');
});
exit($t->finish());
