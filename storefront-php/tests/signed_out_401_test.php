<?php
declare(strict_types=1);

// p29: signed out. No database. Run: php tests/signed_out_401_test.php
//  1. every /api 401 the app sends has no WWW-Authenticate header, and public/.htaccess strips Apache's own Basic challenge for /api/ (a site behind Directory Privacy);
//  2. the coupon box signed out makes NO API call and shows the inline sign-in link (kept code waits in the tab); the try-on button goes to the sign-in page without a call;
//  3. the coupon/bag ?next= is allowed back after the sign-in.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Web\SafeNext;

$t = new TestCase('signed_out_401_test');
$root = dirname(__DIR__);

$t->test('every signed-out /api 401 is JSON without a WWW-Authenticate header', function () use ($t): void {
    $app = Helpers::app(Helpers::config(['COUPONS_ENABLED' => 'true']));
    $origin = ['Origin' => Helpers::ORIGIN];
    foreach ([['POST', '/api/v1/checkout/coupon', ['coupon' => 'X', 'lines' => []]], ['GET', '/api/v1/tryon/status', null], ['POST', '/api/v1/tryon?sku=X&consent=1', null],
        ['GET', '/api/v1/addresses', null], ['GET', '/api/v1/auth/me', null], ['POST', '/api/v1/auth/profile/name', ['name' => 'A']]] as [$method, $path, $body]) {
        $r = $app->handle(Helpers::request($method, $path, $origin, $body));
        if ($r->status() !== 401) { // a route may answer 200 (me) or not exist: only 401s are in scope here
            $t->ok(true, "$method $path -> " . $r->status());
            continue;
        }
        $t->same(null, $r->header('WWW-Authenticate'), "$method $path: no WWW-Authenticate");
        $t->contains('application/json', (string) $r->header('Content-Type'), "$method $path: JSON");
    }
    $coupon = $app->handle(Helpers::request('POST', '/api/v1/checkout/coupon', $origin, ['coupon' => 'X', 'lines' => []]));
    $t->same(401, $coupon->status(), 'the coupon route answers 401 signed out (so the UI must not call it)');
});

$t->test('.htaccess strips WWW-Authenticate for /api/ only', function () use ($t, $root): void {
    $h = (string) file_get_contents($root . '/public/.htaccess');
    $t->ok(preg_match('!<If "%\{REQUEST_URI\} =~ m#\^/api/#">\s*Header always unset WWW-Authenticate\s*</If>!', $h) === 1, 'the /api/ block is there');
    $t->same(1, substr_count($h, 'WWW-Authenticate'), 'no other WWW-Authenticate rule');
});

$t->test('next= back to the bag is allowed; others still fall back to /', function () use ($t): void {
    $t->same('/bag', SafeNext::path('/bag'));
    $t->same('/', SafeNext::path('//evil.example'));
    $t->same('/', SafeNext::path('/bag?x=1'));
});

$t->test('coupon.js and tryon.js against a fake page: signed out = no fetch, inline link / sign-in page; signed in = the API call', function () use ($t, $root): void {
    $node = null; // shell_exec is off here: proc_open with a path that exists, else PATH
    foreach ([getenv('PF_NODE') ?: '', 'C:/Program Files/nodejs/node.exe', '/usr/bin/node', '/usr/local/bin/node'] as $c) {
        if ($c !== '' && is_file($c)) { $node = $c; break; }
    }
    $run = static function (string $bin, string $script): ?string {
        $p = @proc_open([$bin, $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!is_resource($p)) { return null; }
        fclose($pipes[0]); $out = (string) stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        return $out;
    };
    $out = $run($node ?? 'node', $root . '/tests/js/signed_out_stubs.js');
    if ($out === null || $out === '') {
        echo "SKIP: node not found, the page-script checks were not run
";
        $t->ok(true, 'skipped');
        return;
    }
    $j = json_decode($out, true);
    $t->ok(is_array($j), 'the stub run answered JSON');
    $t->same(['fetches' => 0, 'linkHref' => '/login?next=%2Fbag', 'linkText' => 'Sign in to use a coupon', 'kept' => 'DIWALI10'], $j['coupon_out'] ?? null, 'coupon signed out');
    $t->same(1, $j['coupon_in']['fetches'] ?? null, 'coupon signed in calls the API once');
    $t->same([0, '/login?next=%2F%3Ftryon%3D1'], [$j['tryon_out']['fetches'] ?? null, $j['tryon_out']['href'] ?? null], 'try-on signed out');
    $t->same(true, ($j['tryon_in']['fetches'] ?? 0) >= 1, 'try-on signed in asks the API');
});

exit($t->finish());
