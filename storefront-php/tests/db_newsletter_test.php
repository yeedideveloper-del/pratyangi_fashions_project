<?php
declare(strict_types=1);

// p23e: the home-page newsletter sign-up. NEEDS MySQL: the throwaway database on 3399 (*_test), via tools\run_db.ps1 -Only db_newsletter_test.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\Http\DbRateLimitStore;

$t = new TestCase('db_newsletter_test');
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$app = Helpers::app(Helpers::config([]), new FixedClock((float) time()), new DbRateLimitStore(static fn (): PDO => $pdo), null, null, static fn (): PDO => $pdo);
$post = static fn (array $body, array $headers = ['Origin' => Helpers::ORIGIN]) => $app->handle(Helpers::request('POST', '/api/v1/newsletter/subscribe', $headers, $body));
$rows = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn();

$t->test('no Origin = refused by CSRF, nothing saved', function () use ($t, $post, $rows): void {
    $t->same(403, $post(['email' => 'csrf@example.com'], [])->status());
    $t->same(0, $rows());
});
$t->test('a valid email is saved once (201) with a hashed address, a repeat says already (200)', function () use ($t, $post, $rows, $pdo): void {
    $r = $post(['email' => ' Fan@Example.com ']);
    $t->same(201, $r->status(), $r->body());
    $t->same(false, json_decode($r->body(), true)['already']);
    $row = $pdo->query('SELECT email, ip_hash, source FROM newsletter_subscribers')->fetch(PDO::FETCH_ASSOC);
    $t->same(['fan@example.com', 'home', 64], [$row['email'], $row['source'], strlen($row['ip_hash'])]);
    $d = $post(['email' => 'fan@example.com']);
    $t->same([200, true, 1], [$d->status(), json_decode($d->body(), true)['already'], $rows()]);
});
$t->test('an invalid email = 422 on field email, nothing saved', function () use ($t, $post, $rows): void {
    $r = $post(['email' => 'not-an-email']);
    $t->same([422, 'email'], [$r->status(), json_decode($r->body(), true)['field'] ?? null]);
    $t->same(1, $rows());
});
$t->test('the honeypot "website" field = a plain 200, nothing saved', function () use ($t, $post, $rows): void {
    $r = $post(['email' => 'bot@example.com', 'website' => 'http://spam.example']);
    $t->same([200, 1], [$r->status(), $rows()]);
});
$t->test('the rate limit stops a flood (429) and saves nothing more', function () use ($t, $post, $rows): void {
    $codes = [];
    for ($i = 0; $i < 8; $i++) {
        $codes[] = $post(['email' => 'flood' . $i . '@example.com'])->status();
    }
    $t->ok(in_array(429, $codes, true), 'a 429 appears: ' . implode(',', $codes));
    $t->ok($rows() <= 6, 'at most the allowed sign-ups were saved');
});
exit($t->finish());
