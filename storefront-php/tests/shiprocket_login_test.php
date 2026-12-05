<?php
declare(strict_types=1);

// p22. No database, no network: a fake Shiprocket behind the client's transport. Run: php tests/shiprocket_login_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Tmp.php';

use Pratyangi\Shipping\ShiprocketHttpClient;
use Pratyangi\Shipping\ShippingUnavailableException;
use Pratyangi\Support\Logger;

$t = new TestCase('shiprocket_login_test');
$dir = Tmp::dir('pf_p22_');
$mk = static function (int $loginCode, array &$log, array &$lines, int &$now, ?array &$okTokens = null) use ($dir): ShiprocketHttpClient {
    @unlink("$dir/t.json"); @unlink("$dir/t.json.lock");
    $tr = static function (string $m, string $p, ?string $b, ?string $tok) use (&$log, $loginCode, &$okTokens): array {
        $log[] = $p;
        if ($p === '/auth/login') { return $loginCode === 200 ? [200, ['token' => 'tok' . count(array_keys($log, '/auth/login'))]] : [$loginCode, ['message' => 'x']]; }
        $ok = $okTokens === null || in_array($tok, $okTokens, true);
        return $ok ? [200, ['data' => ['available_courier_companies' => [['city' => 'A', 'state' => 'B', 'estimated_delivery_days' => 3]]]]] : [401, []];
    };
    return new ShiprocketHttpClient('e@x.test', 'pw', '500001', "$dir/t.json", static function () use (&$now): int { return $now; }, 10, 'http://x', $tr, new Logger('warn', static function (string $l) use (&$lines): void { $lines[] = $l; }));
};
$logins = static fn (array $log): int => count(array_keys($log, '/auth/login'));

$t->test('token is reused: two checks = one login', function () use ($t, $mk, $logins): void {
    $log = []; $lines = []; $now = 1000;
    $c = $mk(200, $log, $lines, $now);
    $c->serviceability('560001'); $c->serviceability('560002');
    $t->same(1, $logins($log));
    $now += 10 * 86400; $c->serviceability('560003');
    $t->same(2, $logins($log), 'after 9+ days: one fresh login');
});
$t->test('403 login: no second login within 30 minutes, one warn, login again after', function () use ($t, $mk, $logins): void {
    $log = []; $lines = []; $now = 1000;
    $c = $mk(403, $log, $lines, $now);
    foreach ([1, 2, 3] as $i) { $t->throws(ShippingUnavailableException::class, fn () => $c->serviceability('560001')); }
    $t->same(1, $logins($log), 'one login, then paused');
    $t->same(1, count($lines), 'one warn line');
    $t->ok(!str_contains(implode($lines), 'pw'), 'no password in the log');
    $now += 1801;
    $t->throws(ShippingUnavailableException::class, fn () => $c->serviceability('560001'));
    $t->same(2, $logins($log), 'after 30 minutes it may try again');
});
$t->test('401 (expired token): exactly one re-login, then works', function () use ($t, $mk, $logins): void {
    $log = []; $lines = []; $now = 1000; $okTokens = ['tok2'];
    $c = $mk(200, $log, $lines, $now, $okTokens);
    $r = $c->serviceability('560001');
    $t->same(2, $logins($log), 'first token refused, one re-login');
    $t->same(true, $r['serviceable']);
});
exit($t->finish());
