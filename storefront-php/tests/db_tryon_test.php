<?php
declare(strict_types=1);

// p26 AI try-on. NEEDS MySQL: the throwaway database on 3399 (*_test), via tools\run_db.ps1 -Only db_tryon_test. NO real OpenAI call: the transport and the saree-picture read are fakes.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Erp\MockErp;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\NullMailer;
use Pratyangi\Security\Passwords;
use Pratyangi\Security\Tokens;
use Pratyangi\Support\Logger;

$t = new TestCase('db_tryon_test');
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$logs = [];
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$resultB64 = base64_encode('FAKE-RESULT-IMAGE-BYTES');
$calls = 0;
$next = 'ok';
$fakeAi = static function (string $url, array $headers, string $body, int $timeout) use (&$calls, &$next, $resultB64): array {
    $calls++;
    return match ($next) {
        'ok' => ['status' => 200, 'body' => json_encode(['data' => [['b64_json' => $resultB64]]])],
        'refused' => ['status' => 400, 'body' => json_encode(['error' => ['code' => 'moderation_blocked']])],
        'timeout' => ['status' => 0, 'body' => ''],
        default => ['status' => 500, 'body' => '{}'],
    };
};
$make = static function (array $cfg) use ($pdo, &$logs, $fakeAi, $png): App {
    $config = Helpers::config($cfg + ['OTP_PEPPER' => str_repeat('A', 48), 'SMS_ENABLED' => 'false', 'AI_TRYON_ENABLED' => 'true']);
    $app = new App($config, new Logger('debug', static function (string $line) use (&$logs): void { $logs[] = $line; }), new FixedClock((float) time()), static fn (): PDO => $pdo, new NullMailer(),
        new MockErp(dirname(__DIR__) . '/tests/fixtures/mock_erp.json', 'offer-else-retail', 'exclusive'), new DbRateLimitStore(static fn (): PDO => $pdo), [], null, null);
    $app->tryonTransport = $fakeAi;
    $app->tryonFetch = static fn (string $u): string => $png;
    return $app;
};
$hash = Passwords::hash('TestPass123');
$ins = $pdo->prepare('INSERT INTO shop_customers (name, email, password_hash, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3), NOW(3))');
$ids = [];
foreach (['a', 'b', 'c'] as $n) { $ins->execute(["Cust $n", "tryon.$n@example.com", $hash]); $ids[$n] = (int) $pdo->lastInsertId(); }
$sessions = new SessionRepo($pdo);
$cookie = static function (int $id) use ($sessions): array { $tok = Tokens::newToken(); $sessions->create($id, Tokens::sha256($tok), (float) (time() + 86400), 'T'); return ['Cookie' => 'pf_session=' . $tok]; };
$ck = ['a' => $cookie($ids['a']), 'b' => $cookie($ids['b']), 'c' => $cookie($ids['c'])];
$n = 0;
$try = static function (App $app, ?array $cookies, string $sku = 'MOCK-SAR-001', string $query = '&consent=1', ?string $photo = null) use (&$n, $png): array {
    $n++;
    $r = $app->handle(Helpers::request('POST', '/api/v1/tryon?sku=' . $sku . $query, ['Origin' => Helpers::ORIGIN, 'Content-Type' => 'image/png'] + ($cookies ?? []), $photo ?? $png, '198.51.' . ($n % 250) . '.7'));
    return [$r->status(), json_decode($r->body(), true) ?: []];
};
$ok = static fn (string $w = ''): int => (int) $pdo->query('SELECT COUNT(*) FROM tryon_usage WHERE success = 1' . $w)->fetchColumn();
$tmpCount = static fn (): int => count(glob(sys_get_temp_dir() . '/*') ?: []);
$app = $make(['OPENAI_API_KEY' => 'sk-test-0123456789abcdef']);

$t->test('not signed in = 401, the AI is not called', function () use ($t, $app, $try, &$calls): void {
    $t->same(401, $try($app, null)[0]);
    $t->same(0, $calls);
});
$t->test('no OPENAI_API_KEY (flag on) = "not available right now", status says so, no crash', function () use ($t, $make, $try, $ck, &$calls): void {
    $off = $make([]);
    [$s, $b] = $try($off, $ck['a']);
    $t->same([503, 'TRYON_OFF', 'Try-on is not available right now.'], [$s, $b['code'] ?? null, $b['message'] ?? null]);
    $r = $off->handle(Helpers::request('GET', '/api/v1/tryon/status', ['Origin' => Helpers::ORIGIN] + $ck['a']));
    $t->same(false, json_decode($r->body(), true)['available']);
    $t->same(0, $calls);
});
$t->test('consent is required; a bad file is refused before the AI is called', function () use ($t, $app, $try, $ck, &$calls): void {
    $t->same(422, $try($app, $ck['a'], 'MOCK-SAR-001', '')[0]);
    [$s, $b] = $try($app, $ck['a'], 'MOCK-SAR-001', '&consent=1', 'this is not an image');
    $t->same([422, 'TRYON_BAD_PHOTO'], [$s, $b['code'] ?? null]);
    $t->same(404, $try($app, $ck['a'], 'NO-SUCH-SKU')[0]);
    $t->same(0, $calls);
});
$t->test('success counts 1, returns the picture, leaves no temp file, stores no image bytes', function () use ($t, $app, $try, $ck, $ok, $tmpCount, $pdo, &$calls, &$logs, $resultB64): void {
    $before = $tmpCount();
    [$s, $b] = $try($app, $ck['a']);
    $t->same([200, 5, 1, 1], [$s, $b['left'] ?? null, $ok(), $calls]);
    $t->same('data:image/png;base64,' . $resultB64, $b['image'] ?? null);
    $t->same($before, $tmpCount(), 'no temp file left');
    $row = $pdo->query('SELECT * FROM tryon_usage')->fetch(PDO::FETCH_ASSOC);
    $t->same(['MOCK-SAR-001', 1, 'gpt-image-1'], [$row['product_sku'], (int) $row['success'], $row['model']]);
    $dump = json_encode($row) . implode("\n", $logs);
    $t->ok(!str_contains($dump, $resultB64) && !str_contains($dump, base64_encode('FAKE')) && !str_contains($dump, 'iVBOR') && !str_contains($dump, 'sk-test-0123'), 'no image bytes (or key) in the usage row or the logs');
    $t->ok(str_contains(implode("\n", $logs), '"provider":"openai"') && str_contains(implode("\n", $logs), '"status":200'), 'provider + status + ms are logged');
});
$t->test('failures (busy 500, timeout, refused) count 0 and are friendly; no temp file left', function () use ($t, $app, $try, $ck, $ok, $tmpCount, &$next): void {
    $before = $tmpCount();
    foreach (['500' => [503, 'TRYON_BUSY', 'Please try again.'], 'timeout' => [503, 'TRYON_BUSY', 'Please try again.'], 'refused' => [422, 'TRYON_REFUSED', 'Please use a different photo.']] as $mode => $want) {
        $next = $mode;
        [$s, $b] = $try($app, $ck['a']);
        $t->same($want, [$s, $b['code'] ?? null, $b['message'] ?? null], (string) $mode);
    }
    $next = 'ok';
    $t->same(1, $ok(' AND customer_id = ' . $GLOBALS['ids']['a']), 'still only the one success');
    $t->same($before, $tmpCount());
});
$t->test('the 7th try is blocked (6 free tries), the AI is not called', function () use ($t, $app, $try, $ck, $ok, &$calls): void {
    for ($i = 0; $i < 5; $i++) {
        $t->same(200, $try($app, $ck['a'])[0]);
    }
    $before = $calls;
    [$s, $b] = $try($app, $ck['a']);
    $t->same([403, 'TRYON_NO_TRIES', $before], [$s, $b['code'] ?? null, $calls]);
    $t->same(6, $ok(' AND customer_id = ' . $GLOBALS['ids']['a']));
});
$t->test('daily limit for the whole site: "Try again tomorrow", a success never counts past it', function () use ($t, $make, $try, $ck, &$calls, $ok, $pdo): void {
    $pdo->exec('DELETE FROM tryon_usage');
    $small = $make(['OPENAI_API_KEY' => 'sk-test-0123456789abcdef', 'AI_TRYON_DAILY_LIMIT' => '2']);
    $t->same(200, $try($small, $ck['b'])[0]);
    $t->same(200, $try($small, $ck['c'])[0]);
    $before = $calls;
    [$s, $b] = $try($small, $ck['b']);
    $t->same([429, 'TRYON_DAILY', $before], [$s, $b['code'] ?? null, $calls]);
    $t->contains('Try again tomorrow', (string) ($b['message'] ?? ''));
    $t->same(2, $ok());
});
exit($t->finish());
