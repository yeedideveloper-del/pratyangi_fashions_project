<?php
declare(strict_types=1);

// REV-1: review moderation + display, through the App (mock ERP fixture, throwaway DB 3399). Covers: submit (delivered only, also a COD order
// only once Delivered), a second review of the same item = the same row (edit, back to pending), the admin page (key sign-in, CSRF, approve,
// reject + reason, audit who/when), the product page and listing stars + schema.org only with approved reviews, REVIEWS_ENABLED=false = none of it.
// NEEDS MySQL 3399 (*_test): tools\run_db.ps1 -Only db_rev1_test.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Security\Tokens;
use Pratyangi\Support\Logger;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_rev1_test');
$key = bin2hex(random_bytes(20)); // test-only, never printed
$now = (float) time();
$make = static fn (bool $on): App => new App(Helpers::config(['NOTIFY_ADMIN_KEY' => $key, 'REVIEWS_ENABLED' => $on ? 'true' : 'false']), new Logger('silent'), new FixedClock($now),
    static fn (): \PDO => $pdo, new \Pratyangi\Mail\NullMailer(), new \Pratyangi\Erp\MockErp(__DIR__ . '/fixtures/mock_erp.json'), new DbRateLimitStore(static fn (): \PDO => $pdo), ['notifyAdmin' => 100000]);
$pdo->prepare('INSERT INTO shop_customers (name, email, created_at, updated_at) VALUES (?, ?, NOW(3), NOW(3))')->execute(['Priya Lakshmi Rao', 'rev1@example.com']);
$cust = (int) $pdo->lastInsertId();
$token = Tokens::newToken();
(new SessionRepo($pdo))->create($cust, Tokens::sha256($token), $now + 86400, 'TestAgent');
$cookie = ['Cookie' => 'pf_session=' . $token];
$item = static function (string $no, ?string $ship, string $method = 'RAZORPAY', string $sku = 'MOCK-SAR-001') use ($pdo, $cust): int {
    $pdo->prepare("INSERT INTO shop_orders (order_no, customer_id, idempotency_key, payment_method, status, items_total_paise, tax_paise, total_paise, ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode, shipment_status)
        VALUES (?, ?, ?, ?, 'PLACED', 500000, 0, 500000, 'Priya', '9810000777', '12', 'MG Road', 'Hyderabad', 'Telangana', '500001', ?)")->execute([$no, $cust, 'k-' . $no, $method, $ship]);
    $pdo->prepare("INSERT INTO shop_order_items (order_id, sku, name, quantity, unit_price_paise) VALUES (?, ?, 'Kanchipuram Silk Saree', 1, 500000)")->execute([(int) $pdo->query('SELECT id FROM shop_orders WHERE order_no = ' . $pdo->quote($no))->fetchColumn(), $sku]);
    return (int) $pdo->lastInsertId();
};
$api = static function (App $a, string $method, string $path, array $body = [], array $h = []) use ($cookie) {
    $r = $a->handle(Helpers::request($method, '/api/v1' . $path, $h + ['Origin' => Helpers::ORIGIN] + $cookie, $body, '127.0.0.1'));
    return [$r->status(), json_decode($r->body(), true) ?? [], $r];
};
$row = static function (string $sql, array $p = []) use ($pdo): array { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetch(\PDO::FETCH_ASSOC) ?: []; };
$page = static fn (App $a, string $path, array $h = []): string => $a->handle(Helpers::request('GET', $path, $h, null, '127.0.0.1'))->body();

try {
    $app = $make(true);
    $delivered = $item('PFR1', 'delivered');
    $codShipped = $item('PFR2', 'shipped', 'COD');
    $codDelivered = $item('PFR3', 'delivered', 'COD', 'MOCK-SAR-002');

    $t->test('guards: delivered only (COD too), one review per order item', function () use ($t, $app, $api, $delivered, $codShipped, $codDelivered, $row): void {
        $t->same(404, $api($app, 'POST', '/reviews', ['orderItemId' => $codShipped, 'stars' => 5])[0], 'COD order shipped, not Delivered: refused');
        $t->same(200, $api($app, 'POST', '/reviews', ['orderItemId' => $codDelivered, 'stars' => 4, 'text' => 'Lovely'])[0], 'COD order Delivered: accepted');
        $t->same(200, $api($app, 'POST', '/reviews', ['orderItemId' => $delivered, 'stars' => 5, 'text' => 'First'])[0], 'delivered: accepted');
        [$s] = $api($app, 'POST', '/reviews', ['orderItemId' => $delivered, 'stars' => 2, 'text' => 'Second try']);
        $r = $row('SELECT COUNT(*) n, MAX(stars) s, MAX(text) x FROM shop_reviews WHERE order_item_id = ?', [$delivered]);
        $t->same([1, 2, 'Second try'], [(int) $r['n'], (int) $r['s'], $r['x']], 'a second review of the same item = the same row (edited), never a second one (' . $s . ')');
    });

    $t->test('nothing shown while none is approved', function () use ($t, $app, $page): void {
        $p = $page($app, '/product?sku=MOCK-SAR-001');
        $t->ok(!str_contains($p, 'pf_pdpReviews') && !str_contains($p, 'application/ld+json') && !str_contains($p, '0 reviews'), 'product page: no block, no schema, no "0 reviews"');
        $t->ok(!str_contains($page($app, '/new-arrivals'), 'pf_cardRating'), 'listing: no stars');
    });

    $t->test('admin page: key sign-in, CSRF, approve / reject with who and when', function () use ($t, $app, $api, $page, $key, $row, $delivered, $codDelivered): void {
        $t->same(403, $app->handle(Helpers::request('GET', '/admin/reviews'))->status(), 'plain HTTP from elsewhere: 403');
        $t->ok(str_contains($page($app, '/admin/reviews'), 'data-pf-admin-login'), 'signed out: the key form, no reviews');
        $t->same(401, $api($app, 'POST', '/admin/session', ['key' => 'wrong', 'name' => 'Ravi'])[0], 'wrong key: 401');
        $t->same(403, $app->handle(Helpers::request('POST', '/api/v1/admin/session', ['Origin' => 'https://evil.example'], ['key' => $key, 'name' => 'Ravi']))->status(), 'other origin: 403 (CSRF)');
        [$s, , $res] = $api($app, 'POST', '/admin/session', ['key' => $key, 'name' => 'Ravi Kumar']);
        $t->same(200, $s, 'right key: 200');
        $set = $res->cookies()[0] ?? '';
        $t->ok(str_starts_with($set, 'pf_admin=') && str_contains($set, 'HttpOnly'), 'HttpOnly admin cookie');
        $admin = ['Cookie' => explode(';', $set)[0]];
        $html = $page($app, '/admin/reviews', $admin);
        $t->ok(str_contains($html, 'Signed in as Ravi Kumar') && str_contains($html, 'Order PFR1') && str_contains($html, 'Priya ·') && !str_contains($html, 'rev1@example.com'), 'queue: product, first name + order no, no email');
        $id1 = (int) $row('SELECT id FROM shop_reviews WHERE order_item_id = ?', [$delivered])['id'];
        $id2 = (int) $row('SELECT id FROM shop_reviews WHERE order_item_id = ?', [$codDelivered])['id'];
        $t->same(401, $api($app, 'POST', "/admin/reviews/$id1", ['action' => 'approve'])[0], 'no admin cookie: 401');
        $forged = ['Cookie' => 'pf_admin=' . rtrim(strtr(base64_encode('Evil|' . ((int) time() + 999)), '+/', '-_'), '=') . '.' . str_repeat('a', 64)];
        $t->same(401, $api($app, 'POST', "/admin/reviews/$id1", ['action' => 'approve'], $forged)[0], 'forged cookie: 401');
        $t->same(200, $api($app, 'POST', "/admin/reviews/$id1", ['action' => 'approve'], $admin)[0], 'approve: 200');
        $t->same(200, $api($app, 'POST', "/admin/reviews/$id2", ['action' => 'reject', 'reason' => 'Mentions a phone number'], $admin)[0], 'reject: 200');
        $t->same(409, $api($app, 'POST', "/admin/reviews/$id1", ['action' => 'reject'], $admin)[0], 'already handled: 409');
        $a = $row('SELECT status, moderated_by, moderated_at, reject_reason FROM shop_reviews WHERE id = ?', [$id1]);
        $b = $row('SELECT status, moderated_by, reject_reason FROM shop_reviews WHERE id = ?', [$id2]);
        $t->ok($a['status'] === 'approved' && $a['moderated_by'] === 'Ravi Kumar' && $a['moderated_at'] !== null && $a['reject_reason'] === null, 'audit: approved by Ravi Kumar, with a time');
        $t->same(['rejected', 'Ravi Kumar', 'Mentions a phone number'], [$b['status'], $b['moderated_by'], $b['reject_reason']], 'audit: rejected with the reason');
        $t->ok(str_contains($page($app, '/admin/reviews', $admin), 'No reviews are waiting.'), 'queue empty');
    });

    $t->test('approved: product average + count, schema.org, listing stars; rejected never counts', function () use ($t, $make, $page): void {
        $app = $make(true);
        $p = $page($app, '/product?sku=MOCK-SAR-001');
        $t->ok(str_contains($p, 'pf_pdpReviews') && str_contains($p, '(1 review)'), 'product: block with 1 review');
        $t->ok(preg_match('#<script type="application/ld\+json">(.+?)</script>#', $p, $m) === 1 && (json_decode($m[1], true)['aggregateRating'] ?? []) == ['@type' => 'AggregateRating', 'ratingValue' => 2.0, 'reviewCount' => 1, 'bestRating' => 5, 'worstRating' => 1], 'schema.org AggregateRating');
        $p2 = $page($app, '/product?sku=MOCK-SAR-002');
        $t->ok(!str_contains($p2, 'pf_pdpReviews') && !str_contains($p2, 'application/ld+json'), 'rejected only: nothing on that product');
        $l = $page($app, '/new-arrivals');
        $t->same(1, substr_count($l, 'class="pf_cardRating"'), 'listing: stars on the one card with an approved review');
        $t->ok(str_contains($l, 'aria-label="Rated 2 out of 5 from 1 review"'), 'stars are labelled');
    });

    $t->test('REVIEWS_ENABLED=false: no stars, no schema, no admin page or routes', function () use ($t, $make, $page, $api, $key): void {
        $off = $make(false);
        $p = $page($off, '/product?sku=MOCK-SAR-001');
        $t->ok(!str_contains($p, 'pf_pdpReviews') && !str_contains($p, 'application/ld+json'), 'product: none');
        $t->ok(!str_contains($page($off, '/new-arrivals'), 'pf_cardRating'), 'listing: none');
        $t->same(404, $off->handle(Helpers::request('GET', '/admin/reviews'))->status(), 'admin page: 404');
        $t->same(404, $api($off, 'POST', '/admin/session', ['key' => $key, 'name' => 'Ravi'])[0], 'admin route: 404');
    });
} finally {
    DbGuard::clean($pdo);
}
exit($t->finish());
