<?php
declare(strict_types=1);

// No database. Run: php tests/c1_content_test.php
// C1: nothing fake or unfinished on the home page; the floating WhatsApp button; the account links in the menu; the neutral policy line; /contact without DRAFT.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

$t = new TestCase('c1_content_test');
$full = [
    'SHOP_LEGAL_NAME' => 'Sample Legal Name Pvt Ltd', 'SHOP_SE_REG' => 'SEA/RAN/ALO/BN/1425883/2026', 'SHOP_WHATSAPP' => '919989233328',
    'SHOP_SUPPORT_EMAIL' => 'help@example.test', 'SHOP_SOCIAL_INSTAGRAM' => 'https://instagram.example.test/shop',
];
$get = static fn (string $path, array $settings) => Helpers::app(Helpers::config($settings))->handle(Helpers::request('GET', $path))->body();

$t->test('home: no made-up offers, delivery promise or reviews (SF22: Coming soon / Notify me are allowed); a social link only when it is set', function () use ($t, $get, $full): void {
    $home = $get('/', $full);
    foreach (['20%', 'FIRST20', 'Claim Offer', '3–5 days', 'Express shipping', 'reviewCard', 'pending configuration', 'demo'] as $gone) {
        $t->ok(!str_contains($home, $gone), 'home: no ' . $gone);
    }
    $t->contains('id="join"', $home, 'a social link is set');
    $t->contains('href="https://instagram.example.test/shop"', $home);
    $bare = $get('/', array_diff_key($full, ['SHOP_SOCIAL_INSTAGRAM' => 1]));
    $t->ok(!str_contains($bare, 'instagram.example.test'), 'SF22: the block stays (Figma); an empty link is left out');
});

$t->test('the floating WhatsApp button: a wa.me link with the greeting, labelled, hidden when SHOP_WHATSAPP is empty', function () use ($t, $get, $full): void {
    $home = $get('/', $full);
    $t->contains('class="pf_wa" href="https://wa.me/919989233328?text=Hi%20Pratyangi%20Fashions"', $home);
    $t->contains('aria-label="Chat with us on WhatsApp"', $home);
    $t->ok(!str_contains($get('/', ['SHOP_WHATSAPP' => ''] + $full), 'class="pf_wa"'), 'empty: no button');
    $t->contains('class="pf_wa"', $get('/contact', $full), 'also on other pages');
});

$t->test('the shop menu: WOMEN only (no Men, Jewellery or category links) and the account links for a signed-out visitor', function () use ($t, $get, $full): void {
    $page = $get('/login', $full);
    foreach (['<h2>WOMEN</h2>', '<a href="/login">Sign in</a>', '<a href="/signup">Create account</a>'] as $needle) { // EP3f: WOMEN + ACCOUNT only
        $t->contains($needle, $page, $needle);
    }
    $t->ok(!str_contains($page, '<h2>MEN</h2>') && !str_contains($page, '<h2>JEWELLERY</h2>') && !str_contains($page, 'data-pf="logout"'), 'no Men/Jewellery group, no Sign out when signed out');
});

$t->test('policy pages keep DRAFT with one neutral line instead of "[to be decided]"; /contact has no DRAFT and shows the registration number', function () use ($t, $get, $full): void {
    foreach (['/privacy', '/terms', '/refund-policy', '/shipping-policy'] as $path) {
        $b = $get($path, $full);
        $t->ok(!str_contains($b, 'to be decided') && !str_contains($b, '['), $path . ': no placeholder text');
    }
    $c = $get('/contact', $full);
    $t->contains('<dt>Shops &amp; Establishments Reg. No.</dt><dd>SEA/RAN/ALO/BN/1425883/2026</dd>', $c);
    $t->ok(!str_contains($get('/privacy', $full), 'Establishments'), 'the registration number is on /contact only');
    $t->ok(!str_contains($get('/contact', ['SHOP_SE_REG' => ''] + $full), 'Establishments'), 'empty: hidden');
});

$t->test('SF22 landing: all Figma sections in order, real data, Coming soon + Notify me, nothing pretends to work', function () use ($t, $get, $full): void {
    $home = $get('/', $full);
    $order = ['id="categories"', 'id="try-on"', 'id="arrivals"', 'id="reviews"', 'Your Try-On Access', 'How your Try-On access grows', 'id="offers"', 'Where Tradition Meets', 'id="socials"', 'id="why-pratyangi"', 'id="newsletter"', 'f_viWW_footer']; // v53: the mock's 4 products are all in New Arrivals, so Wedding/Festive/Best (no repeats, < 2 cards) are hidden
    $at = -1;
    foreach ($order as $needle) {
        $pos = strpos($home, $needle);
        $t->ok($pos !== false && $pos > $at, 'in Figma order: ' . $needle);
        $at = $pos === false ? $at : $pos;
    }
    $tryOn = (string) strstr((string) strstr($home, 'id="try-on"'), 'id="arrivals"', true);
    $access = (string) strstr((string) strstr($home, 'id="try-access"'), 'id="offers"', true);
    $tryAll = $tryOn . $access;
    $t->same(0, substr_count($tryAll, 'pf_soonBadge">Coming soon<'), 'p23e: flag on = no Coming soon tag; none inside the headings');
    $t->ok(!preg_match('#<h2[^>]*>[^<]*<span class="pf_soonBadge#', $tryAll), 'p23c: no tag inside a title');
    $t->ok(!str_contains($tryAll, '<button') && !str_contains($tryAll, 'type="range"') && !str_contains($tryAll, 'type="file"'), 'try-on: no buttons, slider or upload');
    $t->same(3, substr_count($access, 'href="/account/notifications">Try Your Look <svg'), 'p23b: the three access tiers read Try Your Look with an arrow');
    $offHome = $get('/', ['AI_TRYON_ENABLED' => 'false'] + $full);
    $offTiers = (string) strstr((string) strstr($offHome, '_3CJUpq_cards'), '_3CJUpq_growthHeading', true);
    $t->same(3, substr_count($offTiers, 'href="#try-soon" role="button" data-pf-trysoon>Try Your Look <svg'), 'EP3f: flag off = the three tiers open the launching-soon popup');
    $t->ok(stripos($offHome, 'coming soon') === false, 'EP3f: flag off = no Coming soon anywhere on home');
    $nl = (string) strstr($get('/', $full), 'id="newsletter"');
    $t->ok(str_contains($nl, 'type="email"') && str_contains($nl, '>Subscribe<') && str_contains($nl, 'name="website"'), 'p23e: newsletter = email + Subscribe + honeypot');
    $t->ok(str_contains($get('/bag', $full), 'id="why-pratyangi"') && str_contains($get('/bag', $full), '100% secure checkout with Razorpay'), 'p23e: the Why block shows on the bag page');
    $t->ok(!str_contains($get('/', $full), 'pf_appBadge'), 'p23e: no app badge block');
    $t->ok(!str_contains($get('/', $full), 'YnyroG_trackAccent'), 'p23b: no grey scroll pill under the category row');
    $t->contains('<a class="_3CJUpq_primary pf24_tryBtn" href="/account/notifications" aria-label="Try AI Now">Try AI Now<img src="/assets/figma/icons/try-arrow.svg" alt="" width="20" height="20"/></a>', $tryOn, 'SF24: Try AI Now as designed, with a Coming soon badge, to the notify page');
    $t->same(4, substr_count($tryAll, 'href="/account/notifications"'), 'every try-on action goes to the notify page');
    $t->contains('Be the first to share your review', $home);
    foreach (['★', 'rating', 'reviewCard'] as $fake) {
        $t->ok(!str_contains($home, $fake), 'no made-up reviews: ' . $fake);
    }
    $t->contains('Follow us for new collections, styling inspiration, behind-the-scenes moments, product videos and exclusive updates.', $home, 'SF24: the Figma Join text');
    foreach (['<h3>Authentic Silk</h3><p>Certified pure silk sourced directly from weavers.</p>', '<h3>Handwoven</h3><p>Each piece is handcrafted by master artisans.</p>', '<h3>Secure Payments</h3><p>100% secure checkout with Razorpay</p>', '<h3>Fast Delivery</h3><p>Shipping across India</p>', '<h3>WhatsApp Support</h3><p>Get help instantly via WhatsApp chat.</p>'] as $point) { // SF24: the approved Why cards
        $t->contains($point, $home, 'why: ' . $point);
    }
    $t->contains('id="newsletter"', $home);
    $t->ok(!preg_match('/\d+\s?%/', strip_tags((string) strstr((string) strstr($home, 'id="offers"'), 'id="join"', true))), 'offers: no % figures');
    $socials = (string) strstr((string) strstr($home, 'id="socials"'), '</section>', true);
    $t->same(5, substr_count($socials, 'class="pf24_card"'), 'SF24: always 5 cards');
    $t->same(4, substr_count($socials, 'class="pf24_card" data-net="') - substr_count($socials, 'data-net="instagram" href='), 'p23c: unset networks are cards without a link');
    $t->same(4, substr_count($socials, 'aria-disabled="true"'), 'p23c: unset networks are not clickable');
    $t->ok(!str_contains($socials, 'href="https://www.instagram.com/"'), 'SF24: the configured network uses its own profile, not the home page');
    $t->contains('href="https://instagram.example.test/shop"', $socials);
    $alias = $get('/', array_diff_key($full, ['SHOP_SOCIAL_INSTAGRAM' => 1]) + ['SOCIAL_YOUTUBE' => 'https://www.youtube.com/']);
    $t->contains('href="https://www.youtube.com/"', $alias, 'SOCIAL_YOUTUBE is read as SHOP_SOCIAL_YOUTUBE');
    $t->ok(str_contains($get('/', $full), 'New offers on the way') && str_contains($get('/', $full), 'id="offers"'), 'p23c G: Exclusive Offers is never hidden (empty-state card)');
    $t->contains('Write a review', $get('/', $full), 'p23c G: reviews empty state');
});

$t->test("p21: home hero sits under the header, above Shop by Category; heading text; EP3f: try-on card shown when AI_TRYON_ENABLED is off, TRY NOW opens the launching-soon popup", function () use ($t, $get, $full): void {
    $off = $get("/", ["AI_TRYON_ENABLED" => "false"] + $full);
    $h = (int) strpos($off, 'class="pf_hero"'); $c = (int) strpos($off, 'id="categories"');
    $t->ok($h > 0 && $h > (int) strpos($off, "<header") && $h < $c, "hero after header, before categories");
    $t->contains("Timeless Sarees <em>for Every Occasion</em>", $off);
    $t->contains("WOVEN WITH HERITAGE", $off);
    $t->ok(!str_contains($off, "RSeura_hero"), "old showroom hero gone");
    $btn = (string) strstr((string) strstr($off, "pf_heroBtn"), ">TRY NOW<", true);
    $t->ok(str_contains($btn, 'href="#try-soon" role="button" data-pf-trysoon') && !str_contains($btn, "aria-disabled"), "EP3f off: TRY NOW opens the popup");
    $t->ok(str_contains($off, "Powered by AI Technology") && !str_contains((string) strstr((string) strstr($off, "pf_heroTry"), "</aside>", true), "pf_soonBadge"), "EP3f off: card shown, no Coming soon chip");
    $t->same(1, substr_count($off, "<h1"), "p21b: exactly one h1 on home");
    $t->ok($h < (int) strpos($off, "<h1") && (int) strpos($off, "<h1") < $c, "p21b: the h1 is the hero heading");
    $t->contains("<h2>Shop by Category</h2>", $off);
    $t->contains("Exquisite collection of pure silk sarees crafted to make every moment memorable.", $off);
    $hero = (string) strstr((string) strstr($off, 'class="pf_hero"'), "</section>", true);
    $t->ok(!str_contains($hero, "lazy") && substr_count($hero, 'loading="eager"') >= 1 && str_contains($hero, 'fetchpriority="high"'), "p21b: hero pictures eager, model high priority");
    $t->contains('<link rel="preload" as="image" href="/assets/hero/', substr($off, 0, (int) strpos($off, "<body")), "p21b: hero picture preloaded in head");
    $t->ok(!str_contains($off, "class=\"pf_heroPh\""), "p21b: no placeholder box when DEMO_UI is off");
    $on = (string) strstr((string) strstr($get("/", ["AI_TRYON_ENABLED" => "true"] + $full), "pf_heroBtn"), ">TRY NOW<", true);
    $t->contains('href="/account/notifications"', $on, "on: TRY NOW links");
});

$t->test("EP3f: AI_TRYON_ENABLED=false = home try-on sections + hero card shown, every try button opens the launching-soon popup, no Coming soon, no real try-on; true = real links", function () use ($t, $get, $full): void {
    $p = $get("/", ["AI_TRYON_ENABLED" => "false"] + $full);
    foreach (['id="try-on"', 'id="try-access"', "Try on using AI", "Try AI Now", "Your Try-On Access", "Powered by AI", "pf_heroTry"] as $shown) {
        $t->contains($shown, $p, "off: shown " . $shown);
    }
    $t->same(5, substr_count($p, 'data-pf-trysoon'), 'off: TRY NOW + Try AI Now + 3 tiers open the popup');
    $t->ok(!str_contains($p, 'data-pf-try ') && !str_contains($p, 'data-pf-try"') && !str_contains($p, 'tryon.js') && !str_contains($p, 'href="/account/notifications"') && stripos($p, 'coming soon') === false, 'off: no real try-on, no notify links, no Coming soon');
    $t->contains('id="arrivals"', $p, "off: the rest of home still renders");
    foreach (["MOCK-SAR-001", "MOCK-KUR-001"] as $sku) {
        $prod = $get("/product?sku=" . $sku, ["AI_TRYON_ENABLED" => "false"] + $full);
        $t->ok(!str_contains($prod, "data-pf-try") && !str_contains($prod, "Powered by AI") && !str_contains($prod, "tryon.js"), "off: product page " . $sku . " has no try-on button");
    }
    $onProd = $get("/product?sku=MOCK-SAR-001", ["AI_TRYON_ENABLED" => "true"] + $full);
    $t->ok(str_contains($onProd, "data-pf-try") && str_contains($onProd, "tryon.js"), "on: the product page has the try-on button (so the off check means something)");
    $p = $get("/", ["AI_TRYON_ENABLED" => "true"] + $full); $on = (string) strstr((string) strstr($p, "id=\"try-on\""), "id=\"arrivals\"", true) . (string) strstr((string) strstr($p, "id=\"try-access\""), "id=\"offers\"", true);
    $t->ok(!str_contains($on, "aria-disabled") && !str_contains($p, "data-pf-trysoon") && str_contains($on, "pf_soonBadge\">AVAILABLE<") && str_contains($on, "Try all our beautiful"), "on: real links, real badges, no popup hooks");
});

exit($t->finish());
