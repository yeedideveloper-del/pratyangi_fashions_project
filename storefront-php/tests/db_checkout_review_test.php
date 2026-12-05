<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php: port 3399, database ending _test). Run: tools\run_db.ps1 -Only db_checkout_review_test
// SF35 /checkout/review (Figma 1:14374 Review & Place Order): sign-in needed; only the customer's own address (else back to /checkout);
// the default address when none is asked for; the bag hooks for bag-page.js and the Place Order hook for checkout-pay.js; no made-up offers.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';

use Pratyangi\Auth\SessionRepo;
use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Security\Tokens;

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('db_checkout_review_test');
$app = Helpers::app(Helpers::config([]), null, new DbRateLimitStore(static fn (): \PDO => $pdo), null, null, static fn (): \PDO => $pdo);

try {
    $customer = static function (string $email) use ($pdo): int {
        $pdo->prepare('INSERT INTO shop_customers (name, email) VALUES (?, ?)')->execute(['Review Buyer', $email]);
        return (int) $pdo->lastInsertId();
    };
    $address = static function (int $customerId, string $name, int $default) use ($pdo): int {
        $pdo->prepare('INSERT INTO shop_customer_addresses (customer_id, recipient_name, phone, house, street, city, state, pincode, is_default) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$customerId, $name, '9876543210', '50-1-16', 'Seethammadhara', 'Visakhapatnam', 'Andhra Pradesh', '530013', $default]);
        return (int) $pdo->lastInsertId();
    };
    $session = static function (int $customerId) use ($pdo): array {
        $token = Tokens::newToken();
        (new SessionRepo($pdo))->create($customerId, Tokens::sha256($token), (float) (time() + 86400), 'TestAgent');
        return ['Cookie' => 'pf_session=' . $token];
    };
    $get = static fn (string $uri, array $headers = []) => $app->handle(Helpers::request('GET', $uri, $headers));

    $a = $customer('rv-buyer-a@example.com');
    $b = $customer('rv-buyer-b@example.com');
    $aHome = $address($a, 'Gaurav Kumar', 1);
    $aOffice = $address($a, 'Office Desk', 0);
    $bHome = $address($b, 'Someone Else', 1);
    $cookieA = $session($a);

    $t->test('signed out: sent to sign in', function () use ($t, $get): void {
        $r = $get('/checkout/review');
        $t->same(302, $r->status(), '302');
        $t->ok(str_starts_with((string) $r->header('Location'), '/login?next=/checkout/review'), 'to /login with next');
    });

    $t->test('GOLIVE2: session expired at checkout: sign in, then back to /checkout/review; the bag is untouched', function () use ($t, $get): void {
        $t->same('/checkout/review', \Pratyangi\Web\SafeNext::path('/checkout/review'), 'the return address is allowed');
        $t->same('/', \Pratyangi\Web\SafeNext::path('//evil.example/checkout/review'), 'nothing else');
        $login = $get('/login?next=/checkout/review')->body();
        $t->contains('data-pf-next="/checkout/review"', $login, 'the sign-in page goes back to the review step');
        $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/checkout-pay.js');
        $t->ok(str_contains($js, "if (r.status === 401) { win.location.assign('/login?next=' + (win.location.pathname === '/checkout/review' ? '/checkout/review' : '/checkout'));"), 'Pay: a 401 sends the customer to sign in with the return address');
        $t->ok(!preg_match('/status === 401[^
]*localStorage\.removeItem/', $js), 'the 401 path does not clear the bag');
    });

    $t->test('own address only; default when none asked', function () use ($t, $get, $cookieA, $aOffice, $bHome): void {
        $def = $get('/checkout/review', $cookieA);
        $t->same(200, $def->status(), 'default address: 200');
        $t->contains('Gaurav Kumar', $def->body(), 'default address shown');
        $other = $get('/checkout/review?address=' . $aOffice, $cookieA);
        $t->contains('Office Desk', $other->body(), 'chosen address shown');
        $t->ok(!str_contains($other->body(), 'Gaurav Kumar'), 'only the chosen one');
        $foreign = $get('/checkout/review?address=' . $bHome, $cookieA);
        $t->same([302, '/checkout'], [$foreign->status(), $foreign->header('Location')], "another customer's address: back to /checkout");
        $t->ok(!str_contains($foreign->body(), 'Someone Else'), 'never shows it');
        $t->same('/checkout', $get('/checkout/review?address=abc', $cookieA)->header('Location'), 'bad id: back to /checkout');
    });

    $t->test('the real page: bag hooks, Place Order hook, no made-up data', function () use ($t, $get, $cookieA, $aHome): void {
        $body = $get('/checkout/review?address=' . $aHome, $cookieA)->body();
        foreach (['data-pf-bag-page="checkout"', 'data-pf="bag-items"', 'data-pf="total"', 'name="selected_address" value="' . $aHome . '" checked', 'Review &amp; Place Order', 'aria-current="step"', '/assets/bag-page.js'] as $needle) {
            $t->contains($needle, $body, 'has ' . $needle);
        }
        foreach (['WELCOME10', 'Coupon applied', 'You are saving', 'FREE Shipping'] as $fake) {
            $t->ok(!str_contains($body, $fake), 'no ' . $fake);
        }
        $t->ok(str_contains($body, 'Payment opens soon') && !str_contains($body, 'data-pf-pay'), 'payments off (test config): no Place Order button');
    });

    $t->test('SF36 payments on: Place Order starts Razorpay here (unchanged checkout-pay.js)', function () use ($t, $pdo, $cookieA, $aHome): void {
        $on = Helpers::app(Helpers::config(['PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_abcdefghij1234', 'RAZORPAY_KEY_SECRET' => str_repeat('s', 24), 'ERP_ORDER_KEY' => str_repeat('o', 32)]), null, new DbRateLimitStore(static fn (): \PDO => $pdo), null, null, static fn (): \PDO => $pdo);
        $body = $on->handle(Helpers::request('GET', '/checkout/review?address=' . $aHome, $cookieA))->body();
        foreach (['data-pf-pay>', 'Place Order', '/assets/checkout-pay.js', /* P1: receipt email box only for mobile-only accounts */ 'data-pf="pay-note"'] as $n) {
            $t->contains($n, $body, 'has ' . $n);
        }
    });
} finally {
    DbGuard::clean($pdo);
}
exit($t->finish());
