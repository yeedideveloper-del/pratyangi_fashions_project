<?php
declare(strict_types=1);

// EP4g: GET /api/v1/admin/orders/<no>/invoice for ERP staff: key required (none/wrong = 401), HTTPS or local only, paid orders only,
// and the very same PDF + PFO number the customer downloads. NEEDS MySQL 3399 (*_test): tools\run_db.ps1 -Only db_admin_invoice_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\App;
use Pratyangi\Auth\SessionRepo;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Security\Tokens;
use Pratyangi\Support\Logger;

if ((int) (getenv('PF_TEST_DB_PORT') ?: 0) !== 3399) {
    fwrite(STDERR, "REFUSED: runs only on port 3399\n");
    exit(2);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_admin_invoice_test');
$key = bin2hex(random_bytes(20)); // test-only, never printed
$now = (float) time();
$mailer = new class implements \Pratyangi\Mail\Mailer {
    public function isAvailable(): bool { return true; }
    public function send(string $to, string $subject, string $text, ?string $html = null, array $attachments = []): void {}
};
$app = new App(Helpers::config(['NOTIFY_ADMIN_KEY' => $key, 'SHOP_SUPPORT_EMAIL' => 'info@example.com']), new Logger('error', static function (string $l): void {}), new FixedClock($now),
    static fn (): \PDO => $pdo, $mailer, new \Pratyangi\Erp\MockErp(__DIR__ . '/fixtures/mock_erp.json'), new DbRateLimitStore(static fn (): \PDO => $pdo));
$pdo->prepare('INSERT INTO shop_customers (name, email, mobile, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3))')->execute(['Inv Buyer', 'inv@example.com', '+919800000161']);
$cust = (int) $pdo->lastInsertId();
$token = Tokens::newToken();
(new SessionRepo($pdo))->create($cust, Tokens::sha256($token), $now + 86400, 'TestAgent');
$repo = new \Pratyangi\Orders\OrderRepo($pdo, new FixedClock($now));
$mk = static function (string $no, bool $paid) use ($repo, $cust): void {
    $id = $repo->create(['orderNo' => $no, 'customerId' => $cust, 'key' => 'inv-key-' . $no, 'itemsTotalPaise' => 71800, 'taxPaise' => 3419, 'totalPaise' => 84800, 'shippingPaise' => 13000,
        'shipTo' => ['name' => 'AP Buyer', 'phone' => '9989233328', 'house' => '4-1', 'street' => 'MG Road', 'city' => 'Vijayawada', 'state' => 'Andhra Pradesh', 'pincode' => '520001'],
        'items' => [['sku' => 'SAR-718', 'name' => 'Cotton Saree', 'quantity' => 1, 'unitPricePaise' => 71800, 'taxPaise' => 3419]]])['order']->id;
    if ($paid) {
        $repo->markPaid($id, 'order_' . $no . 'ABCDEFGHIJ', 'pay_' . $no . 'ABCDEFGHIJ', 84800);
    }
};
$mk('PFINVPAID1', true);
$mk('PFINVUNPD1', false);
$admin = static fn (string $no, ?string $k, string $ip = '127.0.0.1') => $app->handle(Helpers::request('GET', '/api/v1/admin/orders/' . $no . '/invoice', $k === null ? [] : ['Authorization' => 'Bearer ' . $k], null, $ip));

$t->test('no key / wrong key = 401, no PDF', function () use ($t, $admin): void {
    $t->same(401, $admin('PFINVPAID1', null)->status());
    $t->same(401, $admin('PFINVPAID1', 'wrong-key-wrong-key-wrong')->status());
});
$t->test('not HTTPS and not local = 403', function () use ($t, $admin, $key): void {
    $t->same(403, $admin('PFINVPAID1', $key, '203.0.113.9')->status());
});
$t->test('unknown or unpaid order = 404', function () use ($t, $admin, $key): void {
    $t->same(404, $admin('PFNOSUCH1', $key)->status());
    $t->same(404, $admin('PFINVUNPD1', $key)->status());
});
$t->test('staff PDF = the customer\'s PDF (same PFO number, same bytes apart from nothing)', function () use ($t, $admin, $key, $app, $token): void {
    $staff = $admin('PFINVPAID1', $key);
    $t->same([200, 'application/pdf'], [$staff->status(), $staff->header('Content-Type')]);
    $t->ok(str_starts_with($staff->body(), '%PDF'), 'a PDF');
    $cust = $app->handle(Helpers::request('GET', '/account/orders/pfinvpaid1/invoice', ['Cookie' => 'pf_session=' . $token]));
    $t->same(200, $cust->status());
    $t->same($cust->header('Content-Disposition'), $staff->header('Content-Disposition'), 'same invoice number (filename)');
    $t->contains('PFO-', (string) $staff->header('Content-Disposition'));
    $t->same(md5($cust->body()), md5($staff->body()), 'same PDF');
});
exit($t->finish());
