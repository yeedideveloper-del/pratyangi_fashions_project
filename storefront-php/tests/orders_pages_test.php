<?php
declare(strict_types=1);

// No database. UI7b: receipt codes, the order rules (cancel before shipping, return inside the window), the order pages with the DEMO_UI
// mock orders, the receipt page, and the checkout payment states (off = "Online payment opens soon", on = Razorpay script + CSP).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Demo\DemoData;
use Pratyangi\Orders\OrderCard;
use Pratyangi\Orders\ReceiptCode;

$t = new TestCase('orders_pages_test');
$cust = ['id' => 7, 'name' => 'Asha Rao', 'email' => 'asha@example.com', 'created_at' => '2026-10-03 08:00:00', 'email_verified_at' => '2026-10-03 08:05:00'];
$cookie = ['Cookie' => 'pf_session=abc'];
$app = static function (array $settings) use ($cust) {
    $app = Helpers::app(Helpers::config($settings));
    $page = (new ReflectionProperty($app, 'shopPages'))->getValue($app);
    (new ReflectionProperty($page, 'sessionLookup'))->setValue($page, static fn (string $token): ?array => $cust);
    return $app;
};
$get = static fn ($a, string $path, array $h = []) => $a->handle(Helpers::request('GET', $path, $h));

$t->test('receipt code: round trip, at most 30 characters, a changed id / mac / key is refused', function () use ($t): void {
    $k = str_repeat('k', 64);
    $c = ReceiptCode::make(123, $k);
    $t->same(123, ReceiptCode::check($c, $k));
    $t->ok(strlen(ReceiptCode::make(999999999, $k)) <= 30, 'fits the {code} SMS variable');
    $t->same(null, ReceiptCode::check('124' . substr($c, 3), $k), 'another id with the same mac');
    $t->same(null, ReceiptCode::check(substr($c, 0, -1) . (substr($c, -1) === '0' ? '1' : '0'), $k), 'a changed mac');
    $t->same(null, ReceiptCode::check($c, str_repeat('z', 64)), 'another key');
    foreach (['', '123', 'x', '0x' . str_repeat('a', 20), '123x' . str_repeat('A', 20), $c . 'a'] as $bad) {
        $t->same(null, ReceiptCode::check($bad, $k), 'malformed: ' . $bad);
    }
});

$t->test('rules: cancel only before shipping; return only when delivered and inside RETURN_WINDOW_DAYS', function () use ($t): void {
    $now = 1_800_000_000;
    foreach (['paid' => true, 'packed' => true, 'shipped' => false, 'out' => false, 'delivered' => false, 'cancelled' => false, 'refund' => false] as $s => $ok) {
        $t->same($ok, OrderCard::canCancel(['status' => $s]), 'cancel ' . $s);
    }
    $d = ['status' => 'delivered', 'deliveredAt' => $now - 7 * 86400];
    $t->same(true, OrderCard::canReturn($d, 7, $now), 'day 7 is inside');
    $t->same(false, OrderCard::canReturn($d, 7, $now + 1), 'just after the window');
    $t->same(false, OrderCard::canReturn($d, 0, $now), 'window 0 = no returns');
    $t->same(false, OrderCard::canReturn(['status' => 'shipped', 'deliveredAt' => null], 7, $now));
});

$t->test('DEMO_UI: My Orders lists every mock status; the detail shows the timeline, courier + AWB + track link and the right actions', function () use ($t, $app, $get, $cookie): void {
    $a = $app(['DEMO_UI' => 'true']);
    $list = $get($a, '/account/orders', $cookie)->body();
    foreach (array_merge(OrderCard::STEPS, array_diff_key(OrderCard::OFF, ['rto' => 1])) as $label) { // rto only comes from Delhivery tracking
        $t->contains('>' . $label . '</span>', $list, 'list shows ' . $label);
    }
    $t->same(count(DemoData::orders()), substr_count($list, 'class="pf_ordCard"'));
    $shipped = $get($a, '/account/orders/PF12343', $cookie);
    $t->same(200, $shipped->status());
    $b = $shipped->body();
    $t->contains('Delhivery, AWB 1490123432026', $b);
    $t->contains('rel="noopener noreferrer">Track shipment</a>', $b);
    $t->ok(!str_contains($b, '/cancel"') && !str_contains($b, '/return"'), 'shipped: no cancel, no return');
    $t->contains('<strong>PREVIEW</strong>', $b);
    $b = $get($a, '/account/orders/PF12341', $cookie)->body(); // SF3: no Cancel button (no tested cancel + refund flow); a help link instead
    $t->ok(!str_contains($b, '>Cancel order</a>'), 'no Cancel order');
    $t->contains('Need help with this order? <a href="/account/help">Contact us</a>', $b);
    $t->contains('href="/account/orders/PF12345/return">Request a return</a>', $get($a, '/account/orders/PF12345', $cookie)->body(), 'delivered 2 days ago');
    $t->ok(!str_contains($get($a, '/account/orders/PF12346', $cookie)->body(), '/return"'), 'already returned: no second return');
    $placed = $get($a, '/account/orders/PF12341?placed=1', $cookie)->body();
    foreach (['<h1>Order placed</h1>', 'Order PF12341</p>', 'aria-current="step"', '>View order</a>', '>Continue shopping</a>', 'Amount paid'] as $needle) { // SF6
        $t->contains($needle, $placed, $needle);
    }
    $t->same(404, $get($a, '/account/orders/PF99999', $cookie)->status(), 'unknown order = 404');
    $t->same(302, $get($a, '/account/orders/PF12341')->status(), 'signed out = sign in first');
    $t->same('no-store', $shipped->header('Cache-Control'));
});

$t->test('cancel / return: reason list, then confirm; not allowed states say why; the preview sends nothing', function () use ($t, $app, $get, $cookie): void {
    $a = $app(['DEMO_UI' => 'true']);
    $f = $get($a, '/account/orders/PF12341/cancel', $cookie)->body();
    $t->contains('name="reason" value="Ordered by mistake" required', $f);
    $t->contains('method="get" action="/account/orders/PF12341/cancel"', $f);
    $done = $get($a, '/account/orders/PF12341/cancel?reason=' . rawurlencode('Ordered by mistake'), $cookie)->body();
    $t->contains('Cancellation requested', $done);
    $t->contains('nothing was sent', $done);
    $t->contains('Already shipped. Request a return after delivery.', $get($a, '/account/orders/PF12343/cancel', $cookie)->body());
    $t->contains('not eligible', $get($a, '/account/orders/PF12343/return', $cookie)->body());
    $t->contains('Damaged or defective', $get($a, '/account/orders/PF12345/return', $cookie)->body());
    $odd = $get($a, '/account/orders/PF12341/cancel?reason=' . rawurlencode('<b>x</b>'), $cookie)->body();
    $t->contains('name="reason"', $odd, 'an unknown reason shows the list again');
    $t->ok(!str_contains($odd, '<b>x</b>'), 'never echoed');
});

$t->test('receipt /i?code: preview code only with DEMO_UI; garbage is 404; a receipt, not a tax invoice; no street address or phone', function () use ($t, $app, $get): void {
    $a = $app(['DEMO_UI' => 'true']);
    $r = $get($a, '/i?demo-PF12345');
    $t->same(200, $r->status());
    $b = $r->body();
    $t->contains('<h1>Payment receipt</h1>', $b);
    $t->contains('Not a tax invoice.', $b);
    $t->contains('Priya Sharma, Hyderabad, Telangana 500081', $b);
    $t->ok(!str_contains($b, 'Banjara Hills'), 'no street address on a forwardable link');
    $t->same('noindex', $r->header('X-Robots-Tag'));
    $t->same('no-store', $r->header('Cache-Control'));
    $t->same(404, $get($a, '/i?nonsense')->status());
    $t->same(404, $get($a, '/i')->status());
    $t->same(404, $get($app(['DEMO_UI' => 'false']), '/i?demo-PF12345')->status(), 'no preview receipts without DEMO_UI');
});

$t->test('checkout payment: off = "Online payment opens soon" (no pay script); on = Razorpay script + CSP; DEMO_UI = simulate link', function () use ($t, $app, $get, $cookie): void {
    $off = $get($app([]), '/checkout', $cookie);
    $t->contains('Payment opens soon</button>', $off->body()); // SF15 label
    $t->ok(!str_contains($off->header('Content-Security-Policy') ?? '', 'razorpay'), 'no Razorpay in the CSP while off');
    $demo = $get($app(['DEMO_UI' => 'true']), '/checkout', $cookie)->body();
    $t->contains('href="/checkout/demo-confirmation"', $demo);
    $t->ok(str_contains($off->body(), 'data-pf="pincode"') && !str_contains($off->body(), 'data-courier="1"'), 'v54: the Delivers-to line is shown with the courier off too (zone map), without the courier flag');
    $on = $get($app(['PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_abcdefghij1234', 'RAZORPAY_KEY_SECRET' => str_repeat('s', 24), 'ERP_ORDER_KEY' => str_repeat('o', 32)]), '/checkout', $cookie);
    // SF36: /checkout = the address step; Continue goes to /checkout/review, where Razorpay starts (db_checkout_review_test)
    $t->contains('href="/checkout/review" data-pf-continue', $on->body());
    $t->contains('<script defer src="/assets/checkout-continue.js"></script>', $on->body());
    $t->ok(!str_contains($on->body(), 'data-pf-pay>') && !str_contains($on->body(), 'checkout-pay.js'), 'no pay button on the address step');
    $csp = (string) $on->header('Content-Security-Policy');
    $t->contains("script-src 'self' https://checkout.razorpay.com", $csp);
    $t->contains('frame-src https://api.razorpay.com', $csp);
    $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/checkout-pay.js');
    $t->contains("post('/api/v1/payments/razorpay/order', receiptBody({ addressId: addressId(), lines: lines() })", $js, 'the order request carries the address, sku/quantity lines and (SF4) an optional receipt email: the server prices it');
    $t->contains('amount: rp.amountPaise', $js, 'Razorpay is opened with the server amount');
});

exit($t->finish());
