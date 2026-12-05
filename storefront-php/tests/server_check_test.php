<?php
declare(strict_types=1);

// No database, no network. Run: php tests/server_check_test.php
// /server-check (tools/server_check.php): refuses without the key, shows no secret; STAGING=true adds X-Robots-Tag; the staging settings template loads.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Config;

$t = new TestCase('server_check_test');
$key = 'k3y-for-the-check-0123456789';
$secrets = ['DB_PASS' => 'DbPassSecret123', 'SMTP_PASS' => 'SmtpPassSecret123', 'SMTP_USER' => 'smtp-user-secret', 'SMTP_HOST' => 'smtp.secret.example', 'ERP_CATALOG_KEY' => 'ErpCatalogSecret1-0123456789-0123456789', 'ERP_ORDER_KEY' => 'ErpOrderSecret1-0123456789-0123456789ab'];
$get = static fn (array $settings, string $uri) => Helpers::app(Helpers::config($settings))->handle(Helpers::request('GET', $uri));

$t->test('refuses (404) when the key is empty, missing or wrong', function () use ($t, $get, $key): void {
    $t->same(404, $get([], '/server-check?key=anything')->status(), 'no key in the settings');
    $t->same(404, $get(['SERVER_CHECK_KEY' => $key], '/server-check')->status(), 'no key given');
    $t->same(404, $get(['SERVER_CHECK_KEY' => $key], '/server-check?key=wrong')->status(), 'wrong key');
    $t->same(404, $get(['SERVER_CHECK_KEY' => ''], '/server-check?key=')->status(), 'empty equals empty must not pass');
});

$t->test('with the key: PHP, extensions, database, folders, mail, ERP; a failing database says FAIL; no secret value appears', function () use ($t, $get, $key, $secrets): void {
    $r = $get(['SERVER_CHECK_KEY' => $key, 'MAIL_MODE' => 'smtp', 'ERP_MODE' => 'http', 'ERP_BASE_URL' => 'http://127.0.0.1:9', 'APP_ENV' => 'test'] + $secrets, '/server-check?key=' . $key);
    $t->same(200, $r->status());
    $t->same('no-store', $r->header('Cache-Control'));
    $d = $r->decoded();
    foreach (['php', 'php patched', 'ext pdo_mysql', 'database', 'writable storage', 'writable cache', 'mail', 'erp', 'erp reachable', 'staging'] as $row) {
        $t->ok(isset($d[$row]), 'row ' . $row);
    }
    $t->contains('FAIL', $d['database'], 'the test app has no database');
    $t->contains('settings present', $d['mail']);
    $t->contains('FAIL', $d['erp reachable'], 'nothing listens on port 9');
    foreach ($secrets as $name => $value) {
        $t->ok(!str_contains($r->body(), $value), $name . ' is not printed');
    }
});

$t->test('SF20 sms row: mode + missing key names only; all four set = settings present; no value printed', function () use ($t, $get, $key): void {
    $base = ['SERVER_CHECK_KEY' => $key, 'APP_ENV' => 'test', 'SMS_MODE' => 'http', 'SMS_ENABLED' => 'false'];
    $r = $get($base + ['SMS_APIKEY' => 'SmsKeySecret-0123456789', 'SMS_USERNAME' => ''], '/server-check?key=' . $key);
    $t->same('mode http (SMS_ENABLED=false), missing: SMS_API_URL, SMS_USERNAME, SMS_SENDER_ID', $r->decoded()['sms'] ?? null);
    $t->ok(!str_contains($r->body(), 'SmsKeySecret'), 'SMS_APIKEY is not printed');
    $all = ['SMS_API_URL' => 'https://sms.example.com/v3/api.php', 'SMS_USERNAME' => 'smsUserSecret', 'SMS_APIKEY' => 'SmsKeySecret-0123456789', 'SMS_SENDER_ID' => 'PRTYNG'];
    $r = $get($base + $all, '/server-check?key=' . $key);
    $t->same('mode http (SMS_ENABLED=false), settings present', $r->decoded()['sms'] ?? null);
    foreach ($all as $name => $value) {
        $t->ok(!str_contains($r->body(), $value), $name . ' is not printed');
    }
});

$t->test('robots.txt: STAGING=true disallows everything; otherwise allow + Sitemap; sitemap.xml lists the fixed pages on WEB_ORIGIN', function () use ($t, $get): void {
    $r = $get(['STAGING' => 'true', 'WEB_ORIGIN' => 'https://test.pratyangi.com'], '/robots.txt');
    $t->same([200, "User-agent: *\nDisallow: /\n"], [$r->status(), $r->body()]);
    $t->contains('text/plain', (string) $r->header('Content-Type'));
    $r = $get(['STAGING' => 'false', 'WEB_ORIGIN' => 'https://www.pratyangi.com'], '/robots.txt');
    $t->same("User-agent: *\nAllow: /\nSitemap: https://www.pratyangi.com/sitemap.xml\n", $r->body());
    $r = $get(['STAGING' => 'false', 'WEB_ORIGIN' => 'https://www.pratyangi.com'], '/sitemap.xml');
    $t->same(200, $r->status());
    $t->contains('application/xml', (string) $r->header('Content-Type'));
    foreach (['<loc>https://www.pratyangi.com/</loc>', '/new-arrivals</loc>', '/contact</loc>', '/privacy</loc>', '/terms</loc>', '/refund-policy</loc>', '/shipping-policy</loc>'] as $needle) {
        $t->contains($needle, $r->body());
    }
    $t->same(true, simplexml_load_string($r->body()) !== false, 'well-formed XML');
});

$t->test('/server-check shows the version from public/version.txt, or says it is not a built version', function () use ($t): void {
    $file = dirname(__DIR__) . '/public/version.txt';
    $t->same(false, is_file($file), 'version.txt is made by the build, never kept in the source tree');
    $r = (require dirname(__DIR__) . '/tools/server_check.php')(Helpers::config(['SERVER_CHECK_KEY' => 'k' . str_repeat('x', 20)]), Helpers::request('GET', '/server-check?key=k' . str_repeat('x', 20)), static fn () => throw new \RuntimeException('no db'));
    $t->same('not a built version', $r->decoded()['version']);
    file_put_contents($file, "v3\n2026-10-30\nsummary\n");
    try {
        $r = (require dirname(__DIR__) . '/tools/server_check.php')(Helpers::config(['SERVER_CHECK_KEY' => 'k' . str_repeat('x', 20)]), Helpers::request('GET', '/server-check?key=k' . str_repeat('x', 20)), static fn () => throw new \RuntimeException('no db'));
        $t->same('v3', $r->decoded()['version']);
    } finally {
        unlink($file);
    }
});

$t->test('STAGING=true: every answer carries X-Robots-Tag noindex; otherwise none', function () use ($t, $get): void {
    $t->contains('noindex', (string) $get(['STAGING' => 'true'], '/privacy')->header('X-Robots-Tag'));
    $t->contains('noindex', (string) $get(['STAGING' => 'true'], '/api/v1/health')->header('X-Robots-Tag'));
    $t->same(null, $get([], '/privacy')->header('X-Robots-Tag'));
    $t->throws(\Pratyangi\ConfigException::class, static fn () => Helpers::config(['STAGING' => 'yes']));
});

$t->test('config.staging.example.php: loads without a problem and has the staging, payment and SMS switches the plan needs', function () use ($t): void {
    $s = require dirname(__DIR__) . '/config.staging.example.php';
    $c = new Config($s);
    $t->same(true, $c->staging);
    $t->same(false, $c->paymentsEnabled);
    $t->same(false, $c->checkoutEnabled);
    $t->same(false, $c->smsEnabled);
    $t->same('https://test.pratyangi.com', $s['WEB_ORIGIN']);
    $t->same('Vistaraverse E-Cart Private Limited', $c->shopLegalName);
    $t->same('919989233328', $c->shopWhatsapp);
    $t->ok(!array_key_exists('SHOP_REGISTERED_OFFICE', $s), 'no registered office');
    foreach (require dirname(__DIR__) . '/config.example.php' as $name => $_) {
        $t->ok(array_key_exists($name, $s), 'the staging file lists ' . $name);
    }
});
$t->test('FIX2: a check that throws is a red row with 200, never a 500', function () use ($t): void {
    $db = new class {
        public function query(string $sql): object
        {
            if ($sql === 'SELECT 1') {
                return new \stdClass();
            }
            throw new \LogicException('boom');
        }
    };
    $k = 'k' . str_repeat('x', 20);
    $r = (require dirname(__DIR__) . '/tools/server_check.php')(Helpers::config(['SERVER_CHECK_KEY' => $k]), Helpers::request('GET', '/server-check?key=' . $k), static fn () => $db);
    $t->same(200, $r->status());
    $rows = json_decode($r->body(), true);
    $t->same('ok', $rows['database']);
    $t->contains('FAIL LogicException at ', $rows['check stopped'] ?? '');
    $t->same(false, str_contains($r->body(), 'boom'), 'no exception text on the page');
});
$t->test('FIX2: php patched: 8.3.36+, 8.4.27+, 8.5.12+ ok; older patches and branches FAIL', function () use ($t): void {
    $cases = ['8.3.36' => true, '8.3.40' => true, '8.3.35' => false, '8.4.27' => true, '8.4.26' => false, '8.5.12' => true, '8.5.11' => false,
        '8.2.99' => false, '8.1.0' => false, '8.6.0' => true, '9.0.1' => true, '8.3.36-dev' => false];
    foreach ($cases as $v => $want) {
        $t->same($want, \Pratyangi\Support\PhpPatch::ok($v), $v);
    }
});

exit($t->finish());
