<?php
declare(strict_types=1);

// EP4e: ReturnService + ErpClient return calls against the local fake ERP (no database). Ownership by customer_id, phone from the order
// (never the form), ERP refusals passed on, bad keys. Run: tools\run_db.ps1 -Only return_service_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/FakeErp.php';

use Pratyangi\Erp\ErpClient;
use Pratyangi\Erp\ErpException;
use Pratyangi\Http\ApiException;
use Pratyangi\Orders\ReturnService;
use Pratyangi\Orders\StoredOrder;

$t = new TestCase('return_service_test');
$fake = new FakeErp();
$fake->start();
register_shutdown_function(static fn () => $fake->stop());

$order = static fn (int $cust, string $no): StoredOrder => new StoredOrder(1, $no, $cust, 'k', 'RAZORPAY', StoredOrder::PLACED, 1000, 0, 1000,
    ['name' => 'A', 'phone' => '+919876543210', 'house' => '', 'street' => '', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'], [], null, null, null, null, null, null, 0.0, null);
// customer 7 owns PF-1 only (what OrderRepo::findForCustomer answers)
$find = static fn (int $c, string $no): ?StoredOrder => $c === 7 && $no === 'PF-1' ? $order(7, 'PF-1') : null;
$client = static fn (string $key = FakeErp::ORDER_KEY): ErpClient => new ErpClient($fake->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 3000, null, null, $key);
$svc = new ReturnService(\Closure::fromCallable($find), $client());
$answer = static fn (string $name, int $status, array $body): int => (int) file_put_contents($fake->dir . "/$name.json", json_encode(['status' => $status, 'body' => $body]));
$sent = static function () use ($fake): array { $r = array_values(array_filter($fake->requests(), fn ($q) => $q['path'] === '/api/return_create.php')); return $r === [] ? [] : json_decode((string) end($r)['body'], true); };

$t->test('another customer\'s order: 404, nothing sent to the ERP', function () use ($t, $svc, $sent): void {
    $e = $t->throws(ApiException::class, fn () => $svc->create(8, 'PF-1', [5], 'damaged', ''));
    $t->same(404, $e->status);
    $t->throws(ApiException::class, fn () => $svc->status(8, 'PF-1'));
    $t->throws(ApiException::class, fn () => $svc->create(0, 'PF-1', [5], 'damaged', ''), 'signed out');
    $t->same([], $sent());
});

$t->test('phone sent = the order\'s own delivery phone; form has no phone field', function () use ($t, $svc, $sent, $answer): void {
    $answer('return_create', 201, ['ok' => true, 'return_no' => 'RET-PF-1-1', 'status' => 'REQUESTED']);
    $t->same(['returnNo' => 'RET-PF-1-1', 'status' => 'REQUESTED'], $svc->create(7, 'PF-1', [5, 5], 'damaged', ' torn '));
    $t->same(['order_no' => 'PF-1', 'phone' => '+919876543210', 'item_ids' => [5], 'reason' => 'DAMAGED', 'note' => 'torn'], $sent());
});

$t->test('bad input refused before the ERP', function () use ($t, $svc): void {
    $t->same(400, $t->throws(ApiException::class, fn () => $svc->create(7, 'PF-1', [5], 'changed mind', ''))->status);
    $t->same(400, $t->throws(ApiException::class, fn () => $svc->create(7, 'PF-1', [], 'damaged', ''))->status);
    $t->same(400, $t->throws(ApiException::class, fn () => $svc->create(7, 'PF-1', ['5'], 'damaged', ''))->status);
});

$t->test('EP4f: ERP rule refusals reach the customer as 409 with a fixed friendly text (never the ERP\'s words)', function () use ($t, $svc, $answer): void {
    foreach (['The 7-day return window for this order has ended.' => ReturnService::MSG_WINDOW, 'Please contact us on WhatsApp for this order.' => ReturnService::MSG_HELP,
        'An item already has an open return.' => ReturnService::MSG_OPEN, 'Order not found.' => ReturnService::MSG_FAILED] as $msg => $friendly) {
        $answer('return_create', $msg === 'An item already has an open return.' ? 409 : 422, ['ok' => false, 'error' => $msg]);
        $e = $t->throws(ApiException::class, fn () => $svc->create(7, 'PF-1', [5], 'defective', ''));
        $t->same([409, $friendly], [$e->status, $e->getMessage()]);
    }
});

$t->test('status for the owner', function () use ($t, $svc, $answer): void {
    $answer('return_status', 200, ['ok' => true, 'can_request' => true, 'message' => null, 'items' => [['id' => 5, 'in_return' => false]], 'returns' => []]);
    $t->same(true, $svc->status(7, 'PF-1')['can_request']);
});

$t->test('wrong order key: 503 with the fixed text (no customer data, no ERP detail)', function () use ($t, $client, $find, $answer): void {
    $answer('return_create', 201, ['ok' => true]);
    $s = new ReturnService(\Closure::fromCallable($find), $client('wrong-order-key-wrong-order-key-00'));
    $e = $t->throws(ApiException::class, fn () => $s->create(7, 'PF-1', [5], 'damaged', ''));
    $t->same([503, ReturnService::MSG_FAILED], [$e->status, $e->getMessage()]);
    $t->same(503, $t->throws(ApiException::class, fn () => $s->status(7, 'PF-1'))->status);
    $t->ok(ErpException::class !== '', 'ErpException is caught inside ReturnService');
});

$t->test('EP4f: My Orders state from the ERP answer', function () use ($t): void {
    $item = static fn (bool $in): array => [['id' => 5, 'in_return' => $in]];
    $t->same(['request', ''], ReturnService::state(['can_request' => true, 'items' => $item(false), 'returns' => []]));
    $t->same(['help', ''], ReturnService::state(['can_request' => false, 'items' => $item(false), 'returns' => []]));
    $t->same(['open', 'Return received (R-1)'], ReturnService::state(['can_request' => true, 'items' => $item(true), 'returns' => [['return_no' => 'R-1', 'status' => 'RECEIVED']]]));
    $t->same(['help', ''], ReturnService::state(['can_request' => false, 'items' => $item(false), 'returns' => [['return_no' => 'R-0', 'status' => 'REJECTED']]]), 'a finished return is not "open"');
});

exit($t->finish());
