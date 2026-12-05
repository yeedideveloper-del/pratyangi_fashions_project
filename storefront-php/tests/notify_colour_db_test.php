<?php
declare(strict_types=1);

// v54h2: "Notify me" on a sold-out COLOUR of a design whose other colours are in stock is saved (201), never "in stock now";
// the in-stock colour of the same design is still refused (409). Mock ERP: MOCK-SAR-001 Maroon 101 (4 left) + Gold 102 (0 left).
// NEEDS MySQL (throwaway, tests/lib/DbGuard.php). Run: tools\run_db.ps1 -Only notify_colour_db_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

$t = new TestCase('notify_colour_db_test');
$pdo = DbGuard::connect();
$app = Helpers::app(null, null, null, null, null, static fn (): \PDO => $pdo);
$post = static fn (array $body) => $app->handle(Helpers::request('POST', '/api/v1/catalog/notify', ['Origin' => Helpers::ORIGIN], $body, '198.51.100.77'));
$pdo->exec("DELETE FROM shop_stock_alerts WHERE sku = 'MOCK-SAR-001'");
$t->test('sold-out colour of a design with other colours in stock: saved', function () use ($t, $post, $pdo): void {
    $r = $post(['email' => 'fan@example.com', 'sku' => 'MOCK-SAR-001', 'colourId' => 102]);
    $t->same(201, $r->status(), $r->body());
    $t->same(1, (int) $pdo->query("SELECT COUNT(*) FROM shop_stock_alerts WHERE sku = 'MOCK-SAR-001' AND colour_id = 102 AND email = 'fan@example.com'")->fetchColumn());
});
$t->test('the in-stock colour of the same design: refused (409), nothing saved', function () use ($t, $post, $pdo): void {
    $r = $post(['email' => 'fan@example.com', 'sku' => 'MOCK-SAR-001', 'colourId' => 101]);
    $t->same(409, $r->status(), $r->body());
    $t->same(0, (int) $pdo->query("SELECT COUNT(*) FROM shop_stock_alerts WHERE sku = 'MOCK-SAR-001' AND colour_id = 101")->fetchColumn());
});
$pdo->exec("DELETE FROM shop_stock_alerts WHERE sku = 'MOCK-SAR-001'");
exit($t->finish());
