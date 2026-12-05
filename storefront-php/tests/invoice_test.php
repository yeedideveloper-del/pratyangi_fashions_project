<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php). Run: tools\run_db.ps1 -Only invoice_test
// P4: GST tax invoice series PFO/<FY>/<5 digits>: order of numbers, FY rollover 31 Mar -> 1 Apr (India time), once per order under replay,
// CGST+SGST in Telangana else IGST, the Rs 2 example (taxable 1.90, CGST 0.05, SGST 0.05), amount in words. Saves an example PDF to .claude\snapshots\p4\.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\Orders\Invoice;
use Pratyangi\Orders\InvoicePdf;
use Pratyangi\Orders\OrderRepo;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('invoice_test');
$clock = new FixedClock((float) time());
$pdo->prepare("INSERT INTO shop_customers (name, email, created_at, updated_at) VALUES ('Invoice Test', ?, NOW(3), NOW(3))")->execute(['inv' . bin2hex(random_bytes(3)) . '@example.com']);
$cust = (int) $pdo->lastInsertId();
$repo = new OrderRepo($pdo, $clock);
$order = static function (string $state) use ($repo, $cust): int {
    return $repo->create(['orderNo' => 'PF-INV' . strtoupper(bin2hex(random_bytes(4))), 'customerId' => $cust, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 200, 'taxPaise' => 10, 'totalPaise' => 200,
        'shipTo' => ['name' => 'Invoice Test', 'phone' => '9876543210', 'house' => '1-2-3', 'street' => 'Madhapur Main Road', 'city' => $state === 'Telangana' ? 'Hyderabad' : 'Bengaluru', 'state' => $state, 'pincode' => $state === 'Telangana' ? '500081' : '560001'],
        'items' => [['sku' => 'MOCK-SAR-001', 'name' => 'Crimson Red Fancy Art Silk Saree with Zari Border (Red)', 'quantity' => 1, 'unitPricePaise' => 200, 'taxPaise' => 10]]])['order']->id;
};
$ist = static fn (string $local): float => (float) (strtotime($local . ' UTC') - 19800); // a wall-clock time in India

$t->test('FY: 31 Mar 23:59 IST is 25-26, 1 Apr 00:00 IST is 26-27', function () use ($t, $ist): void {
    $t->same('25-26', Invoice::fy($ist('2026-03-31 23:59:59')));
    $t->same('26-27', Invoice::fy($ist('2026-04-01 00:00:00')));
    $t->same('99-00', Invoice::fy($ist('2100-01-15 12:00:00')));
});

$t->test('series: sequential per FY, rolls over at 1 Apr, unique', function () use ($t, $pdo, $order, $ist): void {
    $a = Invoice::assign($pdo, $order('Telangana'), $ist('2026-03-30 10:00:00'));
    $b = Invoice::assign($pdo, $order('Telangana'), $ist('2026-03-31 23:59:00'));
    $c = Invoice::assign($pdo, $order('Karnataka'), $ist('2026-04-01 00:01:00'));
    $d = Invoice::assign($pdo, $order('Telangana'), $ist('2026-04-02 09:00:00'));
    $t->same(['PFO/25-26/00001', 'PFO/25-26/00002', 'PFO/26-27/00001', 'PFO/26-27/00002'], [$a['no'], $b['no'], $c['no'], $d['no']]);
});

$t->test('once per order: a replay (browser verify then webhook) keeps the number and does not move the series', function () use ($t, $pdo, $order, $ist): void {
    $id = $order('Telangana');
    $first = Invoice::assign($pdo, $id, $ist('2026-05-01 10:00:00'));
    $again = Invoice::assign($pdo, $id, $ist('2026-05-01 10:00:05'));
    $next = Invoice::assign($pdo, $order('Telangana'), $ist('2026-05-01 10:01:00'));
    $t->same($first, $again);
    $t->same('PFO/26-27/00003', $first['no']);
    $t->same('PFO/26-27/00004', $next['no']);
    $n = $pdo->prepare('SELECT COUNT(*) FROM shop_invoices WHERE order_id = ?');
    $n->execute([$id]);
    $t->same(1, (int) $n->fetchColumn());
});

$t->test('tax inside the price: Rs 2 at 5% = taxable 1.90, CGST 0.05, SGST 0.05; outside Telangana = IGST; odd paisa to SGST', function () use ($t): void {
    $t->same(['taxable' => 190, 'cgst' => 5, 'sgst' => 5, 'igst' => 0], Invoice::split(200, 5, true));
    $t->same(['taxable' => 190, 'cgst' => 0, 'sgst' => 0, 'igst' => 10], Invoice::split(200, 5, Invoice::intraState('Karnataka')));
    $t->same(['taxable' => 973, 'cgst' => 24, 'sgst' => 25, 'igst' => 0], Invoice::split(1022, 5, true)); // tax 49: the odd paisa goes to SGST
    $t->same(['taxable' => 1905, 'cgst' => 47, 'sgst' => 48, 'igst' => 0], Invoice::split(2000, 5, true)); // P5: Rs 20 = CGST 0.47 + SGST 0.48
    $t->same(['cgst' => 47, 'sgst' => 48, 'igst' => 0], \Pratyangi\Support\Gst::split([95], 'Telangana')); // the same split on the order pages and email
});

$t->test('amount in words (Indian grouping)', function () use ($t): void {
    $t->same('Rupees Two Only', Invoice::words(200));
    $t->same('Rupees Thirteen Thousand Nine Hundred Ninety Eight Only', Invoice::words(1399800));
    $t->same('Rupees One Lakh Twenty Three Thousand Four Hundred Fifty Six and Paise Seven Only', Invoice::words(12345607));
});

$t->test('PDF: one page, Tax Invoice, GSTIN, number, IGST outside Telangana, words, computer-generated note', function () use ($t, $pdo, $order, $repo, $cust, $ist): void {
    $id = $order('Karnataka');
    $inv = Invoice::assign($pdo, $id, $ist('2026-05-02 11:00:00'));
    $o = $repo->findById($id);
    $pdf = InvoicePdf::render($o, $inv);
    foreach (['%PDF-1.4', '(Tax Invoice)', '36AAMCV3017H1Z9', $inv['no'], '(IGST)', 'Rupees Two Only', 'computer-generated invoice', 'Authorised signatory', '%%EOF'] as $needle) {
        $t->ok(str_contains($pdf, $needle), 'PDF has ' . $needle);
    }
    $t->ok(!str_contains($pdf, '(CGST)'), 'no CGST outside Telangana');
    $local = InvoicePdf::render($repo->findById($order('Telangana')), ['no' => 'PFO/26-27/99999', 'issuedAt' => '2026-05-02 05:30:00.000']);
    $t->ok(str_contains($local, '(CGST)') && str_contains($local, '(SGST)') && !str_contains($local, '(IGST)'), 'CGST + SGST in Telangana');
    $dir = dirname(__DIR__) . '/.claude/snapshots/p4';
    if (is_dir($dir) || mkdir($dir, 0775, true)) {
        file_put_contents($dir . '/invoice-example-telangana.pdf', $local);
        file_put_contents($dir . '/invoice-example-igst.pdf', $pdf);
    }
});
exit($t->finish());
