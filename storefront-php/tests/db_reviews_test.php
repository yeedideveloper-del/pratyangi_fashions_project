<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php: port 3399, database ending _test). Run: tools\run_db.ps1 -Only db_reviews_test
// SF32 review rules: only the order's customer, only after shipment_status = 'delivered', one review per order item,
// edit = back to pending, delete only your own, the product page sees approved reviews only (0 approved = count 0, no average).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\Config;
use Pratyangi\Http\ApiException;
use Pratyangi\Reviews\ReviewRepo;

$pdo = DbGuard::connect();
$pdo->exec((string) file_get_contents(dirname(__DIR__) . '/sql/014_reviews.sql')); // CREATE TABLE IF NOT EXISTS: safe to repeat
DbGuard::clean($pdo);
$t = new TestCase('db_reviews_test');
$repo = new ReviewRepo($pdo);

$customer = static function (string $email) use ($pdo): int {
    $pdo->prepare('INSERT INTO shop_customers (name, email) VALUES (?, ?)')->execute(['Review Tester', $email]);
    return (int) $pdo->lastInsertId();
};
$order = static function (int $customerId, string $no, ?string $shipment) use ($pdo): int {
    $pdo->prepare("INSERT INTO shop_orders (order_no, customer_id, idempotency_key, status, items_total_paise, tax_paise, total_paise, ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode, shipment_status)
        VALUES (?, ?, ?, 'PLACED', 500000, 0, 500000, 'Priya Buyer', '9810000777', '12 Lotus Lane', 'MG Road', 'Hyderabad', 'Telangana', '500001', ?)")->execute([$no, $customerId, 'k-' . $no, $shipment]);
    $orderId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO shop_order_items (order_id, sku, name, quantity, unit_price_paise) VALUES (?, 'SKU-RV-1', 'Kanchipuram Silk Saree', 1, 500000)")->execute([$orderId]);
    return (int) $pdo->lastInsertId();
};
$fails = static function (callable $fn, int $status): bool {
    try {
        $fn();
    } catch (ApiException $e) {
        return $e->status === $status;
    }
    return false;
};

try {
    $a = $customer('rv-a@example.com');
    $b = $customer('rv-b@example.com');
    $delivered = $order($a, 'PFRV1', 'delivered');
    $shipped = $order($a, 'PFRV2', 'shipped');
    $notShipped = $order($a, 'PFRV3', null);

    $t->test('eligibility: owner + delivered only', function () use ($t, $repo, $a, $b, $delivered, $shipped, $notShipped, $fails): void {
        $t->ok($repo->eligibleItem($a, $delivered) !== null, 'owner, delivered: may review');
        $t->ok($repo->eligibleItem($a, $shipped) === null, 'shipped, not delivered: no');
        $t->ok($repo->eligibleItem($a, $notShipped) === null, 'no shipment: no');
        $t->ok($repo->eligibleItem($b, $delivered) === null, 'another customer: no');
        $t->ok($fails(fn () => $repo->save($b, $delivered, 5, 'not mine'), 404), 'save by another customer refused (404)');
        $t->ok($fails(fn () => $repo->save($a, $shipped, 5, 'too early'), 404), 'save before delivery refused (404)');
    });

    $t->test('validation: 1-5 stars, text <= 500', function () use ($t, $repo, $a, $delivered, $fails): void {
        foreach ([0, 6, '5', null, 4.5] as $bad) {
            $t->ok($fails(fn () => $repo->save($a, $delivered, $bad, ''), 422), 'stars ' . json_encode($bad) . ' refused (422)');
        }
        $t->ok($fails(fn () => $repo->save($a, $delivered, 4, str_repeat('a', 501)), 422), '501 characters refused');
    });

    $t->test('one review per order item; edit goes back to pending', function () use ($t, $repo, $pdo, $a, $delivered): void {
        $id = $repo->save($a, $delivered, 4, '  Lovely   drape ');
        $row = $pdo->query('SELECT COUNT(*) AS n, MAX(stars) AS s, MAX(text) AS x, MAX(status) AS st FROM shop_reviews')->fetch(\PDO::FETCH_ASSOC);
        $t->same(['1', '4', 'Lovely drape', 'pending'], [(string) $row['n'], (string) $row['s'], $row['x'], $row['st']], 'saved once, text trimmed, pending');
        $pdo->prepare("UPDATE shop_reviews SET status = 'approved' WHERE id = ?")->execute([$id]);
        $id2 = $repo->save($a, $delivered, 5, 'Even better');
        $row = $pdo->query('SELECT COUNT(*) AS n, MAX(stars) AS s, MAX(status) AS st FROM shop_reviews')->fetch(\PDO::FETCH_ASSOC);
        $t->same([$id, '1', '5', 'pending'], [$id2, (string) $row['n'], (string) $row['s'], $row['st']], 'second save edits the same row and needs approval again');
        $mine = $repo->forCustomer($a);
        $t->same([1, 0], [count($mine['reviewed']), count($mine['pending'])], 'account page: 1 reviewed, the shipped/unshipped items are not offered');
    });

    $t->test('product page: approved only', function () use ($t, $repo, $pdo, $a, $delivered): void {
        $t->same(['count' => 0, 'average' => 0.0, 'list' => []], $repo->approved('SKU-RV-1'), 'pending only = nothing shown');
        $pdo->exec("UPDATE shop_reviews SET status = 'rejected'");
        $t->same(0, $repo->approved('SKU-RV-1')['count'], 'rejected = nothing shown');
        $pdo->exec("UPDATE shop_reviews SET status = 'approved'");
        $r = $repo->approved('SKU-RV-1');
        $t->same([1, 5.0, 'Even better'], [$r['count'], $r['average'], $r['list'][0]['text']], 'approved = shown with count and average');
    });

    $t->test('delete: only your own', function () use ($t, $repo, $pdo, $a, $b): void {
        $id = (int) $pdo->query('SELECT id FROM shop_reviews')->fetchColumn();
        $t->ok(!$repo->delete($b, $id), 'another customer cannot delete it');
        $t->ok($repo->delete($a, $id), 'the author deletes it');
        $t->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shop_reviews')->fetchColumn(), 'gone');
        $t->ok(!$repo->delete($a, $id), 'second delete = not found');
    });

    $t->test('flag and live build', function () use ($t): void {
        $t->ok(Helpers::config([])->reviewsEnabled === false, 'REVIEWS_ENABLED defaults to false');
        foreach (['config.example.php', 'config.staging.example.php', 'config.live.example.php'] as $f) {
            $t->ok(str_contains((string) file_get_contents(dirname(__DIR__) . '/' . $f), "'REVIEWS_ENABLED' => 'false'"), $f . ': REVIEWS_ENABLED false');
        }
        $pdp = (string) file_get_contents(dirname(__DIR__) . '/app/Views/catalog/product.php');
        $t->ok(!str_contains($pdp, '126 reviews') && !str_contains($pdp, 'demo_reviews'), 'product page: no made-up review path left');
    });
} finally {
    DbGuard::clean($pdo);
}
exit($t->finish());
