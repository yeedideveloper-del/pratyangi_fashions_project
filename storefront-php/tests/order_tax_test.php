<?php
declare(strict_types=1);

// No database. FIX3: the order page and the payment receipt show the GST inside the paid price: Telangana = CGST + SGST, else IGST,
// each the sum of the saved per-line figures; an older order (no per-line figures) shows its total GST only.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Orders\OrderCard;
use Pratyangi\Orders\StoredOrder;
use Pratyangi\Views\View;

$t = new TestCase('order_tax_test');
$order = static function (string $state, array $lineTaxes) {
    $row = ['id' => 1, 'order_no' => 'PF10001', 'customer_id' => 1, 'idempotency_key' => 'k', 'payment_method' => 'RAZORPAY', 'status' => StoredOrder::PLACED,
        'items_total_paise' => 259900, 'tax_paise' => array_sum($lineTaxes) ?: 12376, 'total_paise' => 259900, 'ship_name' => 'Priya', 'ship_phone' => '9876543210',
        'ship_house' => '1', 'ship_street' => 'Road 2', 'ship_city' => 'City', 'ship_state' => $state, 'ship_pincode' => '500081', 'payment_ref' => 'pay_1',
        'paid_amount_paise' => 259900, 'paid_at' => '2026-11-04 10:00:00.000', 'created_at' => '2026-11-04 09:59:00.000', 'placed_at' => null, 'razorpay_order_id' => null,
        'razorpay_key_tag' => null, 'razorpay_order_at' => null, 'awb' => null, 'courier' => null, 'shipment_status' => null, 'last_tracked_at' => null];
    $items = array_map(static fn (int $tax): array => ['sku' => 'S', 'name' => 'Fancy Saree', 'quantity' => 1, 'unitPricePaise' => 259900, 'taxPaise' => $tax], $lineTaxes ?: [0]);
    return StoredOrder::fromRow($row, $items);
};

$t->test('2,599.00 delivered in Telangana: CGST 61.88 + SGST 61.88; elsewhere: IGST 123.76', function () use ($t, $order): void {
    $t->same([['CGST (included)', '₹61.88'], ['SGST (included)', '₹61.88']], OrderCard::taxRows($order('Telangana', [12376])));
    $t->same([['IGST (included)', '₹123.76']], OrderCard::taxRows($order('Karnataka', [12376])));
    $t->same([['GST (included)', '₹123.76']], OrderCard::taxRows($order('Telangana', [])), 'an order from before FIX3: total GST only');
});

$t->test('receipt and order page print the rows; the amount paid is the price (nothing added)', function () use ($t, $order): void {
    $card = OrderCard::fromStored($order('Telangana', [12376]), 'key');
    foreach (['orders/receipt', 'orders/detail'] as $view) {
        $html = View::render($view, ['account' => null, 'o' => $card, 'placed' => false, 'canCancel' => false, 'canReturn' => false, 'photos' => []]); // SF8: the detail page shows item photos
        $t->contains('<dt>Items (incl. of all taxes)</dt><dd>₹2,599</dd>', $html, $view);
        $t->contains('<dt>CGST (included)</dt><dd>₹61.88</dd></div><div><dt>SGST (included)</dt><dd>₹61.88</dd>', $html, $view);
        $t->contains('₹2,599</dd></div></dl>', $html, $view . ': total = 2,599');
    }
});

exit($t->finish());
