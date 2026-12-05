<?php
declare(strict_types=1);

// No database, no network. Run: php tests/landing_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Erp\NotConnectedErp;
use Pratyangi\Views\View;

$t = new TestCase('landing_test');
$root = dirname(__DIR__);

/** A mock ERP file with the given products (name, price, stock). */
$mockFile = static function (array $rows): string {
    $products = [];
    $stock = [];
    foreach ($rows as $i => [$name, $price, $pieces]) {
        $sku = 'LND-' . $i;
        $products[] = ['sku' => $sku, 'name' => $name, 'category' => 'Sarees', 'fabric' => null, 'pattern_name' => null, 'design_model' => null,
            'color' => null, 'size' => null, 'mrp' => $price, 'retail_price' => $price, 'offer_price' => null, 'tax_rate' => '5.00', 'image_path' => null];
        $stock[$sku] = $pieces;
    }
    $file = Helpers::tempDir('pf_landing_') . '/erp.json';
    file_put_contents($file, json_encode(['products' => $products, 'stock' => $stock], JSON_THROW_ON_ERROR));
    return $file;
};

$t->test('home renders with the shipped mock ERP: names, escaped rupee prices, header and footer', function () use ($t): void {
    $r = Helpers::app()->handle(Helpers::request('GET', '/'));
    $t->same(200, $r->status());
    $t->same('text/html; charset=utf-8', $r->header('Content-Type'));
    $b = $r->body();
    foreach (['Chiffon Dupatta', 'Cotton Handloom Saree', 'Kanjivaram Silk Saree', 'Printed Cotton Kurti'] as $name) {
        $t->contains($name, $b, $name);
    }
    $t->contains('₹11,499', $b); // FIX3: Kanjivaram offer price as is (includes GST)
    $t->contains('<del>₹14,999</del>', $b);
    $t->contains('₹1,199.50', $b);
    $t->contains('Inclusive of all taxes', $b);
    $t->contains('<link rel="preload" as="image" href="/assets/hero/hero_bg_1600.webp?v=', $b, 'p21b: the hero picture is preloaded');    $t->contains('class="pSCCwa_header"', $b);
    $t->contains('class="f_viWW_footer"', $b);
    $t->contains('/assets/css/3wh3hbs4o_ca8.css', $b);
    $t->contains('/assets/site.css', $b);
    // two script tags since step 2B: site.js and bag.js (the cards' "Add to cart"), both same-origin and deferred
    $t->same(4, substr_count($b, '<script'), 'exactly four script tags (site.js, bag.js, tryon.js, cookies.js)');
    $t->contains('<script defer src="/assets/site.js"></script><script defer src="/assets/bag.js"></script>', $b, 'the page scripts: same-origin, deferred, no inline code');
    $t->same(0, preg_match('/\son[a-z]+="/i', $b), 'no inline event handler attributes');
    $t->contains('<span class="pSCCwa_count" data-pf="bag-count" hidden>0</span></a>', $b, 'the bag icon carries the count (site.js fills it from the saved bag)');
    $t->ok(!str_contains($b, '/_next/'), 'no Next.js urls left');
    $t->same(0, preg_match('#<(img|script|link|source|iframe|video|audio|embed|object)\b[^>]*\s(src|href|srcset)="(https?:)?//#i', $b), 'no external resources');
    $t->same(0, preg_match('#url\(([\'"])?(https?:)?//#i', $b), 'no external resources in inline styles');
    preg_match_all('#<a\b[^>]*\shref="(https?:)?//[^"]*"[^>]*>#i', $b, $outbound);
    $t->same(0, preg_match('#class="pf24_(socBtn|card)"[^>]*\shref=#', $b), 'p23c: with no social links configured the buttons and cards are not links');
    foreach ($outbound[0] as $a) {
        $t->ok(str_contains($a, 'target="_blank"') && str_contains($a, 'rel="noopener noreferrer"') && preg_match('#href="https://#', $a) === 1, 'SF24 outbound link: https, new tab, noopener: ' . $a);
    }
    $t->same(false, $r->hasHeader('X-Powered-By'));
});

$t->test('HEAD works and security headers are present on HTML', function () use ($t): void {
    $r = Helpers::app()->handle(Helpers::request('HEAD', '/'));
    $t->same(200, $r->status());
    $t->same('nosniff', $r->header('X-Content-Type-Options'));
    $t->contains("default-src 'self'", (string) $r->header('Content-Security-Policy'));
    $t->ok(!str_contains((string) $r->header('Content-Security-Policy'), 'upgrade-insecure-requests'), 'not upgraded on plain-http test/dev runs');
    $prod = Helpers::app(Helpers::config(['APP_ENV' => 'production', 'ERP_MODE' => 'off', 'MAIL_MODE' => 'smtp', 'OTP_PEPPER' => str_repeat('p', 40), 'SMS_MODE' => 'http', 'SMS_API_URL' => 'https://sms.example.com/api', 'SMS_USERNAME' => 'u', 'SMS_APIKEY' => 'k', 'SMS_SENDER_ID' => 'S', 'SMS_OTP_TEMPLATE_ID' => '1']))->handle(Helpers::request('GET', '/'));
    $t->contains('upgrade-insecure-requests', (string) $prod->header('Content-Security-Policy'));
});

$t->test('sold-out label, low stock, and in-stock products first', function () use ($t, $mockFile): void {
    $file = $mockFile([['Gone Saree', '999.00', 0], ['Last Saree', '987654.50', 2]]);
    $b = Helpers::app(Helpers::config(['ERP_MOCK_FILE' => $file]))->handle(Helpers::request('GET', '/'))->body();
    $t->contains('<span class="JEjkwq_soldOutBadge">Sold out</span>', $b);
    $t->ok(!str_contains($b, 'aria-label="Gone Saree is out of stock"'), 'no out-of-stock button'); // UI9: the badge is the only out-of-stock indicator
    $t->contains(' disabled=""', $b);
    $t->contains('Only 2 left', $b);
    $t->contains('₹9,87,654.50', $b, 'Indian digit grouping');
    $t->ok(strpos($b, 'Last Saree') < strpos($b, 'Gone Saree'), 'in-stock card comes first');
    $arrivals = (string) strstr((string) strstr($b, 'id="arrivals"'), 'id="reviews"', true); // v53: the rows below never repeat New Arrivals
    $t->same(1, substr_count($arrivals, 'JEjkwq_soldOutBadge">'), 'one sold-out badge (no repeat in later rows)');
});

$t->test('a hostile product name is escaped everywhere', function () use ($t, $mockFile): void {
    $evil = '<script>alert("x")</script> O\'Neil & "Sons"';
    $b = Helpers::app(Helpers::config(['ERP_MOCK_FILE' => $mockFile([[$evil, '500.00', 5]])]))->handle(Helpers::request('GET', '/'))->body();
    $t->same(4, substr_count($b, '<script'), 'no raw script tag from the product name (only the four page scripts: site, bag, tryon (p26, flag on), cookies)');
    $t->contains('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; O&#039;Neil &amp; &quot;Sons&quot;', $b);
    $t->same('&lt;a b=&quot;c&quot; &#039;d&#039;&gt;', View::e('<a b="c" \'d\'>'));
});

$t->test('ERP down: friendly message, no product cards, still 200', function () use ($t): void {
    $r = Helpers::app(null, null, null, new NotConnectedErp())->handle(Helpers::request('GET', '/'));
    $t->same(200, $r->status());
    $t->contains('Products are being updated', $r->body());
    $t->ok(!str_contains($r->body(), 'JEjkwq_card'), 'no cards');
    $t->ok(!str_contains($r->body(), 'YnyroG_productGrid'), 'no grid');
});

$t->test('/soon and static assets', function () use ($t, $root): void {
    $app = Helpers::app();
    $r = $app->handle(Helpers::request('GET', '/soon'));
    $t->same(200, $r->status());
    $t->same('text/html; charset=utf-8', $r->header('Content-Type'));
    $t->contains('This page comes in the next build phase', $r->body());
    $t->same(200, $app->handle(Helpers::request('GET', '/soon/'))->status());

    $r = $app->handle(Helpers::request('GET', '/assets/site.css'));
    $t->same(200, $r->status());
    $t->same('text/css; charset=utf-8', $r->header('Content-Type'));
    $t->same(file_get_contents($root . '/public/assets/site.css'), $r->body());
    $t->same(200, $app->handle(Helpers::request('GET', '/assets/css/3wh3hbs4o_ca8.css'))->status());
    $r = $app->handle(Helpers::request('GET', '/assets/images/reference/product-1.webp'));
    $t->same(200, $r->status());
    $t->same('image/webp', $r->header('Content-Type'));
    $t->same(200, $app->handle(Helpers::request('GET', '/assets/icon.svg'))->status());
    // favicon files are real files in public/ (Apache serves them); the layout links each of them
    $page = $app->handle(Helpers::request('GET', '/soon'))->body();
    foreach (['favicon.ico' => '/favicon.ico', 'favicon-32.png' => '/favicon-32.png', 'icon-192.png' => '/icon-192.png', 'icon-512.png' => '/icon-512.png', 'apple-touch-icon.png' => '/apple-touch-icon.png'] as $file => $href) {
        $t->same(true, is_file($root . '/public/' . $file) && filesize($root . '/public/' . $file) > 100, $file . ' exists');
        $t->contains('href="' . $href . '"', $page, $href . ' is linked');
    }
    $t->same([32, 32], array_slice((array) getimagesize($root . '/public/favicon-32.png'), 0, 2));
    $t->same([180, 180], array_slice((array) getimagesize($root . '/public/apple-touch-icon.png'), 0, 2));
    $t->same([192, 192], array_slice((array) getimagesize($root . '/public/icon-192.png'), 0, 2));
    $t->same([512, 512], array_slice((array) getimagesize($root . '/public/icon-512.png'), 0, 2));
    $t->same(200, $app->handle(Helpers::request('HEAD', '/assets/site.css'))->status());

    // site.js is the only JavaScript file served
    $r = $app->handle(Helpers::request('GET', '/assets/site.js'));
    $t->same(200, $r->status());
    $t->same('text/javascript; charset=utf-8', $r->header('Content-Type'));
    $t->same(file_get_contents($root . '/public/assets/site.js'), $r->body());
    $t->contains("script-src 'self'", (string) $r->header('Content-Security-Policy'));
    $t->same(404, $app->handle(Helpers::request('GET', '/assets/other.js'))->status(), 'an unknown .js is 404');

    // every image the page and the copied CSS point to exists
    $html = $app->handle(Helpers::request('GET', '/'))->body();
    $css = (string) file_get_contents($root . '/public/assets/css/3wh3hbs4o_ca8.css');
    preg_match_all('#/assets/images/[A-Za-z0-9_./-]+#', $html . $css, $m);
    foreach (array_unique($m[0]) as $url) {
        $t->ok(is_file($root . '/public' . $url), 'missing ' . $url);
    }
});

$t->test('unknown paths 404, traversal and odd paths blocked', function () use ($t): void {
    $app = Helpers::app();
    foreach (['/nope', '/assets/nope.css', '/assets/', '/assets', '/assets/../app/App.php', '/assets/../../config.example.php',
        '/assets/%2e%2e/app/App.php', '/assets/%2E%2E%2Fapp%2FApp.php', '/assets/css/..%5C..%5Capp%5CApp.php', '/assets/site.css%00.php',
        '/assets/css', '/assets/css/', '/assets/../public/index.php'] as $path) {
        $r = $app->handle(Helpers::request('GET', $path));
        $t->same(404, $r->status(), $path);
        $t->same(str_starts_with($path, '/api') ? '{"message":"That page does not exist."}' : true, str_starts_with($path, '/api') ? $r->body() : str_contains($r->body(), 'Page not found'), $path);
    }
    $t->same(404, $app->handle(Helpers::request('POST', '/'))->status(), 'POST / is not a page');
    $t->same(404, $app->handle(Helpers::request('POST', '/soon'))->status());
});

$t->test('API routes are unaffected', function () use ($t): void {
    $app = Helpers::app();
    $t->same('{"ok":true}', $app->handle(Helpers::request('GET', '/api/v1/health'))->body());
    $t->same(200, $app->handle(Helpers::request('GET', '/api/v1/catalog/products'))->status());
    $t->same(403, $app->handle(Helpers::request('POST', '/api/v1/auth/logout', ['Origin' => 'http://evil.example'], []))->status());
});

$t->test('SF22/v54b Best Sellers on the page: sales ranking, unseen sarees first, then the ones New Arrivals shows; no sales = hidden', function () use ($t, $mockFile): void {
    $counts = ['LND-0' => 50, 'LND-10' => 9, 'LND-9' => 3]; // LND-0 is in New Arrivals (the first 8)
    $file = $mockFile(array_map(static fn (int $i): array => [sprintf('Row Saree %02d', $i), '1000.00', 3], range(0, 10)));
    $pdo = static fn (): \PDO => new class ($counts) extends \PDO {
        public function __construct(private array $rows) {}
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
        {
            return new class ($this->rows) extends \PDOStatement {
                public function __construct(private array $rows) {}
                public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
            };
        }
    };
    $best = static function (string $html): string {
        return (string) strstr((string) strstr($html, 'id="best"'), '</section>', true);
    };
    $b = $best(Helpers::app(Helpers::config(['ERP_MOCK_FILE' => $file]), null, null, null, null, $pdo)->handle(Helpers::request('GET', '/'))->body());
    $p10 = strpos($b, 'Row Saree 10'); $p09 = strpos($b, 'Row Saree 09'); $p00 = strpos($b, 'Row Saree 00');
    $t->ok($p10 !== false && $p09 !== false && $p00 !== false && $p10 < $p09 && $p09 < $p00, 'unseen sellers by rank (10, 09), then the top seller already in New Arrivals');
    $t->same(3, substr_count($b, 'JEjkwq_card'), 'only products that sold');
    $none = Helpers::app(null, null, null, null, null, static fn (): \PDO => throw new \RuntimeException('no db'))->handle(Helpers::request('GET', '/'))->body();
    $t->ok(!str_contains($none, 'id="best"'), 'no database = no sales = Best Sellers hidden (its own pool is empty)');
});

// v54b: home rows. Catalogue of n designs: occasion by i % 3 (Wedding, Festive, none); sold = the 4 highest i with no occasion; offers = 4 more with no occasion.
$skus = static fn (array $r): array => array_column($r, 'sku');
$designs = static function (int $n): array {
    $none = array_values(array_filter(range($n - 1, 0, -1), static fn (int $i): bool => $i % 3 === 2));
    $sold = array_slice($none, 0, 4); $offer = array_slice($none, 4, 4);
    $all = [];
    for ($i = 0; $i < $n; $i++) {
        $all[] = ['sku' => "D$i", 'inStock' => true, 'occasion' => [0 => 'Wedding', 1 => 'Festive', 2 => null][$i % 3], 'price' => 1000, 'mrp' => in_array($i, $offer, true) ? 1200 : 1000, 'newArrival' => null];
    }
    return [$all, array_fill_keys(array_map(static fn (int $i): string => "D$i", $sold), 5)];
};
$run = static function (int $n) use ($designs, $skus): array {
    [$all, $counts] = $designs($n);
    [$na, $rows] = Pratyangi\Web\LandingController::rows($all, $counts, '2026-11-20');
    $shown = array_merge($skus($na), ...array_map($skus, array_values($rows)));
    return [$na, $rows, count($shown) - count(array_unique($shown))];
};
$t->test('v54b rows: Shop Our Sarees tiles never take part (rows() has no tile input)', function () use ($t): void {
    $t->same(['all', 'counts', 'day'], array_map(static fn (\ReflectionParameter $p): string => $p->getName(), (new \ReflectionMethod(Pratyangi\Web\LandingController::class, 'rows'))->getParameters()));
});
$t->test('v54b rows: 30 designs = every row full (4), zero repeats', function () use ($t, $run): void {
    [$na, $rows, $repeats] = $run(30);
    $t->same([8, 4, 4, 4, 4], [count($na), count($rows['wedding']), count($rows['festive']), count($rows['best']), count($rows['offers'])]);
    $t->same(0, $repeats, 'zero repeats');
});
$t->test('v54b rows: 10 designs (the live shop) = every row shown and filled from its own pool, repeats only to fill', function () use ($t, $run): void {
    [$na, $rows, $repeats] = $run(10);
    $t->same([8, 4, 3, 3, 0], [count($na), count($rows['wedding']), count($rows['festive']), count($rows['best']), count($rows['offers'])], 'Wedding pool 4, Festive 3, sold 3, offers none (pool empty)');
    $t->ok($repeats > 0 && $repeats <= 10, "repeats: $repeats");
    echo "       10 designs: $repeats repeated cards across New Arrivals + rows\n";
});
$t->test('v54b rows: 4 designs = rows with a pool of 2+ are shown (repeating), a pool under 2 hides the row', function () use ($t, $run): void {
    [$na, $rows] = $run(4);
    $t->same([4, 2, 1, 0, 0], [count($na), count($rows['wedding']) , count($rows['festive']) + 1, count($rows['best']), count($rows['offers'])], 'Wedding 2 (D0, D3), Festive pool 1 = hidden, no sales, no offers');
    $t->same([], $rows['festive']);
});
$t->test('v54b rows: unseen first, then least-used; pins and sales rank kept', function () use ($t, $skus): void {
    $p = static fn (string $s, ?int $pin = null, ?string $occ = null): array => ['sku' => $s, 'inStock' => true, 'occasion' => $occ, 'mrp' => 1, 'price' => 1, 'newArrival' => $pin];
    $all = [$p('A', 2), $p('B', 1), $p('C', null, 'Wedding'), $p('D'), $p('E'), $p('F')];
    [$na, $rows] = Pratyangi\Web\LandingController::rows($all, ['A' => 50, 'D' => 9, 'C' => 7, 'E' => 3, 'F' => 1], '2026-11-20');
    $t->same(['B', 'A'], $skus($na), 'pin order');
    $t->same(['D', 'C', 'E', 'F'], $skus($rows['best']), 'unseen by sales rank (Wedding has 1 saree = hidden, so C is unseen)');
    [, $rows] = Pratyangi\Web\LandingController::rows($all, ['A' => 50, 'D' => 9], '2026-11-20');
    $t->same(['D', 'A'], $skus($rows['best']), 'fewer than 4 unseen: filled with the shown one (A, in New Arrivals)');
});
$t->test('v54b rows: same order all day, a different order the next day', function () use ($t, $skus): void {
    $all = array_map(static fn (int $i): array => ['sku' => "W$i", 'inStock' => true, 'occasion' => 'Wedding', 'mrp' => 1, 'price' => 1, 'newArrival' => $i === 0 ? 1 : null], range(0, 39));
    $w = static fn (string $d): array => $skus(Pratyangi\Web\LandingController::rows($all, [], $d)[1]['wedding']);
    $t->same($w('2026-11-19'), $w('2026-11-19'), 'same day = same order');
    $t->ok($w('2026-11-19') !== $w('2026-11-20'), 'next day = a different order');
});

exit($t->finish());
