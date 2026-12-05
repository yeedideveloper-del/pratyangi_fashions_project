<?php
declare(strict_types=1);

// No database, no network. Run: php tests/demo_ui_test.php
// DEMO_UI: off by default (no preview page, no preview row, no pill), refused in production, and with it on the preview pages show only DemoData.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Config;
use Pratyangi\ConfigException;
use Pratyangi\Demo\DemoData;

$t = new TestCase('demo_ui_test');
$paths = ['/checkout/address', '/checkout/payment', '/checkout/review', '/account/reviews', '/account/reviews/edit?id=1']; // SF35: /account/membership is a real Coming soon page now
$cust = ['name' => 'Asha Rao', 'email' => 'asha@example.com', 'created_at' => '2026-10-03 08:00:00', 'email_verified_at' => '2026-10-03 08:05:00'];
$cookie = ['Cookie' => 'pf_session=abc'];

/** An App with a fake signed-in customer (no database). */
$app = static function (bool $demo) use ($cust) {
    $app = Helpers::app(Helpers::config(['DEMO_UI' => $demo ? 'true' : 'false']));
    foreach (['landing', 'authPages', 'catalogPages', 'shopPages', 'policyPages', 'demoPages'] as $name) {
        $page = (new ReflectionProperty($app, $name))->getValue($app);
        if ($page !== null) {
            (new ReflectionProperty($page, 'sessionLookup'))->setValue($page, static fn (string $token): ?array => $cust);
        }
    }
    return $app;
};

$t->test('DEMO_UI is off by default; on live it is ignored with a warning (never a crash), on staging allowed', function () use ($t): void {
    $t->same(false, Helpers::config()->demoUi);
    $t->same(true, Helpers::config(['DEMO_UI' => 'true'])->demoUi);
    $prod = ['APP_ENV' => 'production', 'WEB_ORIGIN' => 'https://shop.example.com', 'MAIL_MODE' => 'smtp', 'ERP_MODE' => 'http', 'ERP_BASE_URL' => 'https://erp.example.com', 'ERP_CATALOG_KEY' => str_repeat('k', 32),
        'OTP_PEPPER' => str_repeat('p', 48), 'SMS_ENABLED' => 'false', 'SMS_MODE' => 'log', 'DEMO_UI' => 'true'];
    $live = Helpers::config($prod + ['STAGING' => 'false']);
    $t->same(false, $live->demoUi);
    $t->same(1, count($live->warnings));
    $t->contains('DEMO_UI', $live->warnings[0]);
    $staging = Helpers::config($prod + ['STAGING' => 'true']);
    $t->same(true, $staging->demoUi);
    $t->same([], $staging->warnings);
});

$t->test('SHOP_SINCE_YEAR: empty by default (no "since" claim); a bad value is ignored with a warning, never a crash', function () use ($t): void {
    $t->same('', Helpers::config()->shopSinceYear);
    $t->same('1985', Helpers::config(['SHOP_SINCE_YEAR' => '1985'])->shopSinceYear);
    $bad = Helpers::config(['SHOP_SINCE_YEAR' => 'long ago']);
    $t->same('', $bad->shopSinceYear);
    $t->contains('SHOP_SINCE_YEAR', $bad->warnings[0] ?? '');
    $t->same(false, str_contains((string) file_get_contents(dirname(__DIR__) . '/app/Views/partials/footer.php'), '1985'), 'no hard-coded year in the footer');
});

$t->test('GOOGLE_SCRIPT_PATH (tests only): a same-site path, never a URL, never in production', function () use ($t): void {
    $t->same('/__gsi.js', Helpers::config(['GOOGLE_SCRIPT_PATH' => '/__gsi.js'])->googleScriptPath);
    $t->same(null, Helpers::config()->googleScriptPath);
    foreach (['https://evil.example/x.js', '//evil.example/x.js', 'x.js', '/a/b.js'] as $bad) {
        $t->throws(ConfigException::class, static fn () => Helpers::config(['GOOGLE_SCRIPT_PATH' => $bad]), $bad);
    }
    try {
        new Config(['APP_ENV' => 'production', 'GOOGLE_SCRIPT_PATH' => '/__gsi.js']);
        throw new RuntimeException('production + GOOGLE_SCRIPT_PATH must not start');
    } catch (ConfigException $e) {
        $t->contains('GOOGLE_SCRIPT_PATH', $e->getMessage());
    }
});

$t->test('DEMO_UI=false: the preview pages are ordinary 404s and the account menu has no preview rows', function () use ($t, $app, $paths, $cookie): void {
    $a = $app(false);
    foreach ($paths as $p) {
        $r = $a->handle(Helpers::request('GET', $p, $cookie));
        if (in_array($p, ['/account/reviews', '/checkout/review'], true)) { // SF35: /checkout/review is the real step 3 on live // the real (empty) account pages exist; they must show no preview content
            $t->ok(!str_contains($r->body(), 'pf_d') && !str_contains($r->body(), 'Preview'), $p . ': the real page, no preview content');
            continue;
        }
        $t->same(404, $r->status(), $p);
    }
    $menu = $a->handle(Helpers::request('GET', '/account', $cookie))->body();
    foreach (['pf_dPill', 'Preview'] as $needle) { // SF35 + P5: Membership and My Reviews are listed (Coming soon pages)
        $t->ok(!str_contains($menu, $needle), 'no "' . $needle . '" on /account');
    }
    $t->ok(!str_contains($a->handle(Helpers::request('GET', '/account/payments', $cookie))->body(), 'credit or debit card'), 'no card dialog');
});

$t->test('DEMO_UI=true: every preview page answers 200 with the Preview pill, no inline script or handler, signed out goes to /login', function () use ($t, $app, $paths, $cookie): void {
    $a = $app(true);
    foreach ($paths as $p) {
        $r = $a->handle(Helpers::request('GET', $p, $cookie));
        $t->same(200, $r->status(), $p);
        $b = $r->body();
        $t->contains('Preview', $b, $p);
        $t->same(0, preg_match('/<script(?![^>]*\ssrc=)/i', $b), $p . ': no inline script');
        $t->same(0, preg_match('/\son[a-z]+="/i', $b), $p . ': no inline event handler');
        $t->same('no-store', $r->header('Cache-Control'), $p);
        $t->same(302, $a->handle(Helpers::request('GET', $p))->status(), $p . ' signed out');
    }
    $menu = $a->handle(Helpers::request('GET', '/account', $cookie))->body();
    $t->contains('<strong>Membership</strong>', $menu); // P5; EP3f: no Coming soon tag
});

$t->test('UI8-C: home, footer and account preview content only with DEMO_UI (never on live)', function () use ($t, $app, $cookie): void {
    // SF22: every Figma section is live in both modes (real data, Coming soon, Notify me); the made-up offer code never appears
    $phrases = [];
    $always = ['Exclusive Offers', 'Try on using AI', 'Try-On Access', 'Loved by our Customers', '</strong> circle', 'Step into the'];
    $never = ['FIRST20', 'Claim Offer', 'type="range"'];
    $words = []; // SF5: COD / EMI / app badges are config slots now, never demo content (see the footer slot test below)
    foreach ([false, true] as $demo) {
        $a = $app($demo);
        $home = $a->handle(Helpers::request('GET', '/', $cookie))->body(); // home carries the footer too
        $acct = $a->handle(Helpers::request('GET', '/account', $cookie))->body();
        $tag = $demo ? 'staging' : 'live';
        foreach ($always as $p) {
            $t->ok(str_contains($home, $p), $tag . ' home: "' . $p . '"');
        }
        foreach ($never as $p) {
            $t->ok(!str_contains($home, $p), $tag . ' home never: "' . $p . '"');
        }
        foreach ($words as $w) {
            $t->same($demo, preg_match('/>' . $w . '</', $home) === 1, $tag . ' footer: ' . $w);
        }
        $t->same($demo, str_contains($acct, 'Silver Member'), $tag . ' account: Silver Member');
        $t->same($demo, str_contains($home, 'pf_dPill">Preview<'), $tag . ' home: Preview tag');
        $t->same($demo, str_contains($acct, '(Preview)'), $tag . ' account: Preview tag');
        $t->same($demo, str_contains($home, '/demo.js'), $tag . ' home: demo.js');
    }
    $t->same(false, str_contains($app(false)->handle(Helpers::request('GET', '/account/notifications', $cookie))->body(), 'Recent updates'), 'live notifications: no made-up list');
    // SF7: footer slots: no COD ever; EMI / App Store / Google Play as Preview with DEMO_UI, hidden on live without their config keys
    $home = $app(true)->handle(Helpers::request('GET', '/', $cookie))->body();
    $t->same(false, str_contains($home, '>COD<'), 'demo footer: no COD');
    $t->contains('>EMI<', $home, 'demo footer preview: EMI');
    $t->same(false, str_contains($home, 'pf_appBadge') || str_contains($home, 'App Store') || str_contains($home, 'Google Play'), 'p23e: no app badge block until real store links exist');
    $t->contains('Why PRATYANGI FASHIONS</h2>', $home, 'SF22: Why section is live (approved points only)');
    $live = $app(false)->handle(Helpers::request('GET', '/', $cookie))->body();
    $t->ok(str_contains($live, 'class="pf24_why"') && substr_count($live, 'class="pf24_whyCard"') === 5, 'SF24: live Why section, 5 cards');
    foreach (['Certified pure silk sourced directly from weavers.', 'Each piece is handcrafted by master artisans.', 'Get help instantly via WhatsApp chat.'] as $ok) {
        $t->contains($ok, $live, 'SF24 approved Why text: ' . $ok);
    }
    $t->same(2, substr_count($live, '100% secure checkout with Razorpay') + substr_count($live, 'Shipping across India'), 'p23d: Secure Payments + Fast Delivery carry their real lines');
    $whyHtml = (string) strstr((string) strstr($live, 'id="why-pratyangi"'), '</section>', true); // the page's inline styles hold width:100%
    $t->ok($whyHtml !== '' && substr_count($whyHtml, '100%') === 1 && preg_match('/3\s*\x{2013}?-?\s*5\s*days/u', $live) !== 1, 'SF24: no unapproved claims (only the approved 100% secure checkout line, no 3-5 days)');
    foreach (['>COD<', '>EMI<'] as $p) {
        $t->same(false, str_contains($live, $p), 'live footer without slot config: no ' . $p);
    }
    $prod = $app(true)->handle(Helpers::request('GET', '/product?sku=MOCK-SAR-001', $cookie))->body();
    foreach (['Free delivery above', 'pf_dPill'] /* p12: the real free-delivery line replaces the demo perks */ as $p) {
        $t->contains($p, $prod, 'demo product slot: ' . $p);
    }
    $t->same(false, str_contains($app(false)->handle(Helpers::request('GET', '/product?sku=MOCK-SAR-001', $cookie))->body(), '(126 reviews)'), 'live product: no sample reviews');
    $t->same(false, str_contains($app(true)->handle(Helpers::request('GET', '/product?sku=MOCK-SAR-001', $cookie))->body(), '(126 reviews)'), 'SF32: no sample reviews even with DEMO_UI');
    // UI8-G: Help & Support; Live Chat, COD / discount / membership questions, Free Shipping and Store Locator only on staging
    foreach ([false, true] as $demo) {
        $help = $app($demo)->handle(Helpers::request('GET', '/account/help', $cookie))->body();
        $t->contains('Get Help Quickly', $help);
        $t->contains('Frequently Asked Questions', $help);
        foreach (['Live Chat', 'cash on delivery', 'discount code', 'membership program', 'Free Shipping', 'Store Locator', 'Preview'] as $p) {
            $t->same($demo, str_contains($help, $p), ($demo ? 'staging' : 'live') . ' help: "' . $p . '"');
        }
    }
    $nb = $app(true)->handle(Helpers::request('GET', '/account/notifications', $cookie))->body(); // SF35: no made-up list even with DEMO_UI
    $t->ok(!str_contains($nb, 'Recent updates') && str_contains($nb, 'No notifications yet'), 'staging notifications: Coming soon empty state');
});

$t->test('price rule: Subtotal, Discount, GST (rate and amount), Shipping, Total; never "Inclusive of all taxes"', function () use ($t, $app, $cookie): void {
    $a = $app(true);
    $sum = DemoData::summary(DemoData::lines());
    $t->same($sum['subtotalPaise'] - $sum['discountPaise'] + $sum['gstPaise'] + $sum['shippingPaise'], $sum['totalPaise']);
    foreach (['/checkout/address', '/checkout/payment', '/checkout/review'] as $p) {
        $b = $a->handle(Helpers::request('GET', $p, $cookie))->body();
        $t->ok(stripos($b, 'inclusive of all taxes') === false, $p . ': no "Inclusive of all taxes"');
    }
    $b = $a->handle(Helpers::request('GET', '/checkout/review', $cookie))->body();
    foreach (['Subtotal (3 items)', 'Discount (WELCOME10)', 'GST (5%)', DemoData::inr($sum['gstPaise']), 'Shipping Charges', 'Total Amount', DemoData::inr($sum['totalPaise']), 'Place Order'] as $needle) {
        $t->contains($needle, $b, $needle);
    }
});

$t->test('UI7b prepaid only: UPI and card, no cash on delivery anywhere; the preview "Place Order" lands on the mock order-placed page', function () use ($t, $app, $cookie): void {
    $a = $app(true);
    $b = $a->handle(Helpers::request('GET', '/checkout/payment', $cookie))->body();
    $t->ok(stripos($b, 'cash on delivery') === false && !str_contains($b, 'value="cod"'), 'no COD option');
    $t->contains('aria-disabled="true" data-pf="demo-continue"', $b);
    $t->contains('Credit / Debit Card', $a->handle(Helpers::request('GET', '/checkout/review?pay=card', $cookie))->body());
    $t->contains('<strong>UPI</strong>', $a->handle(Helpers::request('GET', '/checkout/review?pay=cod', $cookie))->body(), 'cod is not a choice: falls back to UPI');
    $r = $a->handle(Helpers::request('GET', '/checkout/demo-confirmation', $cookie));
    $t->same(302, $r->status());
    $t->same('/account/orders/PF12341?placed=1', $r->header('Location'));
    $t->ok(stripos($a->handle(Helpers::request('GET', '/checkout', $cookie))->body(), 'cash on delivery') === false, '/checkout has no COD');
});

$t->test('UI7b no card screens: /account/payments is the real tab (cards saved by Razorpay), no card form or saved card, also with DEMO_UI', function () use ($t, $app, $cookie): void {
    foreach ([false, true] as $demo) {
        $b = $app($demo)->handle(Helpers::request('GET', '/account/payments', $cookie))->body();
        $t->contains('we never store card details.', $b);
        $t->ok(!str_contains($b, 'data-demo-modal') && !str_contains($b, '••••') && stripos($b, 'add card') === false, 'no card dialog or saved card');
    }
});

$t->test('reviews, edit review and membership use the mock data and save nothing', function () use ($t, $app, $cookie): void {
    $a = $app(true);
    $r = $a->handle(Helpers::request('GET', '/account/reviews', $cookie))->body();
    $t->contains('Reviewed (4)', $r);
    $t->contains('Pending Reviews (1)', $r);
    $e = $a->handle(Helpers::request('GET', '/account/reviews/edit?id=1', $cookie))->body();
    $t->contains('Update Review', $e);
    $t->contains('data-demo-toast="Preview only: nothing was saved."', $e);
    $form = substr($e, (int) strpos($e, 'pf_dEditForm'), (int) strpos($e, '</form>', (int) strpos($e, 'pf_dEditForm')) - (int) strpos($e, 'pf_dEditForm'));
    $t->ok($form !== '' && !str_contains($form, 'action=') && !str_contains($form, 'method='), 'the review form posts nowhere');
    $m = $a->handle(Helpers::request('GET', '/account/membership', $cookie))->body();
    // SF35: no made-up tiers, prices or benefits, even on staging
    $t->contains('Membership is not available yet', $m); // EP3f: no Coming soon wording
    $t->ok(stripos($m, 'coming soon') === false, 'EP3f: no Coming soon on the membership page');
    foreach (['Silver', 'Platinum', 'Compare Membership Benefits'] as $needle) {
        $t->ok(!str_contains($m, $needle), 'no ' . $needle);
    }
});

$t->test('demo.js is served and the pages are not cached', function () use ($t, $app): void {
    $r = $app(true)->handle(Helpers::request('GET', '/assets/demo.js'));
    $t->same(200, $r->status());
    $t->contains('text/javascript', (string) $r->header('Content-Type'));
});

exit($t->finish());
