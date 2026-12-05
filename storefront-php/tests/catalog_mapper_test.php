<?php
declare(strict_types=1);

// No database. Run: php tests/catalog_mapper_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Catalog\CatalogCache;
use Pratyangi\Catalog\CatalogMapper;
use Pratyangi\Catalog\CatalogService;
use Pratyangi\Erp\ErpException;
use Pratyangi\Erp\ErpPort;
use Pratyangi\Erp\ErpProduct;
use Pratyangi\Erp\ErpRowMapper;
use Pratyangi\Erp\MockErp;
use Pratyangi\Erp\NotConnectedErp;
use Pratyangi\Http\ApiException;

$t = new TestCase('catalog_mapper_test');
$p = static fn (array $o = []): ErpProduct => new ErpProduct($o['sku'] ?? 'S1', $o['name'] ?? 'Saree', $o['category'] ?? 'Sarees', null, null, null, $o['mrp'] ?? 1499900, $o['price'] ?? 1149950, $o['tax'] ?? 500, $o['image'] ?? null);

$t->test('exactly 12 keys in contract order, rupees as JavaScript prints them', function () use ($t, $p): void {
    $dto = array_intersect_key(CatalogMapper::toDto($p(), 4), array_flip(CatalogMapper::CONTRACT_KEYS)); // STORE16: the API keeps these 12; the page-only keys are added after
    $t->same(['sku', 'name', 'category', 'fabric', 'color', 'size', 'price', 'mrp', 'taxPercent', 'imagePath', 'inStock', 'availableQuantity'], array_keys($dto));
    $t->same('{"sku":"S1","name":"Saree","category":"Sarees","fabric":null,"color":null,"size":null,"price":11499.5,"mrp":14999,"taxPercent":5,"imagePath":null,"inStock":true,"availableQuantity":4}', json_encode($dto));
});

$t->test('stock: capped at 10, inStock from the real count, never negative', function () use ($t, $p): void {
    $t->same(10, CatalogMapper::toDto($p(), 25)['availableQuantity']);
    $t->same(10, CatalogMapper::toDto($p(), 10)['availableQuantity']);
    $t->same(9, CatalogMapper::toDto($p(), 9)['availableQuantity']);
    $zero = CatalogMapper::toDto($p(), 0);
    $t->same([false, 0], [$zero['inStock'], $zero['availableQuantity']]);
    $t->same(0, CatalogMapper::toDto($p(), -3)['availableQuantity']);
});

$t->test('mrp is never below price', function () use ($t, $p): void {
    $t->same(11499.5, CatalogMapper::toDto($p(['mrp' => 0]), 1)['mrp']);
    $t->same(11499.5, CatalogMapper::toDto($p(['mrp' => 1000]), 1)['mrp']);
    $t->same(11499.5, CatalogMapper::toDto($p(['mrp' => 1149950]), 1)['mrp']);
    $t->same(11499.5, CatalogMapper::toDto($p(['mrp' => 100000001]), 1)['mrp']);
});

$t->test('unpriced and over-priced items are hidden', function () use ($t, $p): void {
    $t->same(false, CatalogMapper::isSellable($p(['price' => 0])));
    $t->same(true, CatalogMapper::isSellable($p(['price' => 100000000])));
    $t->same(false, CatalogMapper::isSellable($p(['price' => 100000001])));
});

$t->test('imagePath only under uploads/products/ and only picture files', function () use ($t): void {
    foreach (['uploads/products/a.jpg', 'uploads/products/sub/a-b_c.PNG', 'uploads/products/x.webp'] as $path) {
        $t->same($path, CatalogMapper::verifiedImagePath($path), $path);
    }
    foreach ([null, '', '../../etc/passwd', 'uploads/products/../x.jpg', 'uploads/other/a.jpg', 'http://x/uploads/products/a.jpg', '/uploads/products/a.jpg', 'uploads/products/a.php', 'uploads/products/.hidden.jpg', "uploads/products/a.jpg\n"] as $bad) {
        $t->same(null, CatalogMapper::verifiedImagePath($bad), (string) $bad);
    }
});

$t->test('list is sorted by name then sku', function () use ($t, $p): void {
    $list = CatalogMapper::buildList([$p(['sku' => 'B', 'name' => 'beta']), $p(['sku' => 'A2', 'name' => 'Alpha']), $p(['sku' => 'A1', 'name' => 'Alpha']), $p(['sku' => 'Z', 'name' => 'alpha'])], []);
    $t->same(['Z', 'A1', 'A2', 'B'], array_column($list, 'sku'), 'letters tie: lower case first, then sku');
});

$t->test('row mapping: offer-else-retail, retail-only, tax none, unreadable skipped', function () use ($t): void {
    $row = ['sku' => ' X1 ', 'name' => 'N', 'category' => ' ', 'fabric' => null, 'pattern_name' => null, 'design_model' => null, 'color' => 'Red', 'size' => null, 'mrp' => '100.00', 'retail_price' => '80.00', 'offer_price' => '60.50', 'tax_rate' => '5.00', 'image_path' => null];
    $a = ErpRowMapper::map($row, 'offer-else-retail', 'exclusive');
    $t->same([6050, 10000, 500, 'X1', null], [$a->sellingPricePaise, $a->mrpPaise, $a->taxRateBp, $a->sku, $a->category]);
    $t->same(8000, ErpRowMapper::map($row, 'retail-only', 'exclusive')->sellingPricePaise);
    $t->same(0, ErpRowMapper::map($row, 'offer-else-retail', 'none')->taxRateBp);
    $t->same(8000, ErpRowMapper::map(['offer_price' => '0.00'] + $row, 'offer-else-retail', 'exclusive')->sellingPricePaise, 'a zero offer falls back to retail');
    // FIX2: an unreadable/missing tax rate keeps the row as "Price on request" (taxPercent null), never a guessed rate
    $noTax = ErpRowMapper::map(['tax_rate' => null] + $row, 'offer-else-retail', 'exclusive');
    $t->same(null, $noTax->taxRateBp);
    $t->same(null, CatalogMapper::toDto($noTax, 3)['taxPercent']);
    $t->same(null, \Pratyangi\Views\View::incl(CatalogMapper::toDto($noTax, 3)), 'no rate: no price shown');
    $t->same(60.5, \Pratyangi\Views\View::incl(CatalogMapper::toDto($a, 3)), 'FIX3: the ERP price is shown as is (it includes GST)');
    $t->same(null, ErpRowMapper::map(['tax_rate' => 'x'] + $row, 'offer-else-retail', 'exclusive')->taxRateBp);
    $t->same(0, ErpRowMapper::map(['tax_rate' => 'x'] + $row, 'offer-else-retail', 'none')->taxRateBp);
    $t->same(null, ErpRowMapper::map(['retail_price' => '12,99', 'offer_price' => null] + $row, 'offer-else-retail', 'exclusive'));
    unset($row['color']);
    $t->same(null, ErpRowMapper::map($row, 'offer-else-retail', 'exclusive'), 'a missing key skips the row');
});

$t->test('STORE16: ERP ONLINE1 fields: price = MRP incl. GST, online title + website category, ordered safe photos, pinned order; older ERP still maps', function () use ($t): void {
    $row = ['sku' => 'W1', 'name' => 'Internal name', 'category' => 'Saree', 'fabric' => 'Silk', 'pattern_name' => null, 'design_model' => null, 'color' => 'Maroon', 'size' => null, 'mrp' => '3500.00', 'retail_price' => '3000.00', 'offer_price' => null, 'tax_rate' => '5.00', 'image_path' => 'uploads/products/a.jpg'];
    $new = $row + ['price' => '3500.00', 'online_title' => 'Kanchipuram Pattu Saree – Maroon', 'description' => 'Pure silk.', 'occasion' => 'Wedding', 'web_category' => 'Kanchipuram Pattu',
        'is_new_arrival' => true, 'new_arrival_order' => 2, 'images' => ['uploads/products/b.jpg', '../../etc/passwd', 'uploads/products/a.jpg', 'https://x/y.jpg']];
    $d = CatalogMapper::toDto(ErpRowMapper::map($new, 'offer-else-retail', 'inclusive'), 2);
    $t->same(['Kanchipuram Pattu Saree – Maroon', 'Kanchipuram Pattu', 3500, 3500, 'Pure silk.', 'Wedding', 2], [$d['name'], $d['category'], $d['price'], $d['mrp'], $d['description'], $d['occasion'], $d['newArrival']]);
    $t->same([['uploads/products/b.jpg', 'uploads/products/a.jpg'], 'uploads/products/b.jpg'], [$d['images'], $d['imagePath']], 'unsafe photos dropped; photo 1 = main');
    $t->same(null, CatalogMapper::toDto(ErpRowMapper::map(['is_new_arrival' => false] + $new, 'offer-else-retail', 'inclusive'), 2)['newArrival'], 'not pinned');
    $old = CatalogMapper::toDto(ErpRowMapper::map($row, 'offer-else-retail', 'inclusive'), 2);
    $t->same(['Internal name', 'Saree', 3000, ['uploads/products/a.jpg']], [$old['name'], $old['category'], $old['price'], $old['images']], 'an ERP without ONLINE1 fields maps as before');
    $t->same(CatalogMapper::CONTRACT_KEYS, array_keys(array_intersect_key($d, array_flip(CatalogMapper::CONTRACT_KEYS))));
});

$t->test('STORE16: banners: only uploads/banners pictures, category|product links, at most 10', function () use ($t): void {
    $ok = ['title' => 'Diwali', 'image_desktop' => 'uploads/banners/b1.jpg', 'image_mobile' => 'uploads/banners/b1m.webp', 'link_type' => 'category', 'link_value' => 'Banarasi', 'sort_order' => 1];
    $rows = [$ok, ['image_desktop' => '../x.jpg'] + $ok, ['link_type' => 'url'] + $ok, ['image_mobile' => 'uploads/products/p.jpg'] + $ok, ['title' => ''] + $ok, ['link_type' => 'product', 'link_value' => 'SKU-1'] + $ok];
    $t->same([['title' => 'Diwali', 'imageDesktop' => 'uploads/banners/b1.jpg', 'imageMobile' => 'uploads/banners/b1m.webp', 'linkType' => 'category', 'linkValue' => 'Banarasi'], ['title' => 'Diwali', 'imageDesktop' => 'uploads/banners/b1.jpg', 'imageMobile' => 'uploads/banners/b1m.webp', 'linkType' => 'product', 'linkValue' => 'SKU-1']], \Pratyangi\Erp\ErpBannerMapper::mapAll($rows));
    $t->same(10, count(\Pratyangi\Erp\ErpBannerMapper::mapAll(array_fill(0, 15, $ok))));
});

$t->test('STORE16: menu = Women / Men / Jewellery from website categories with products; empty ones and empty groups left out; banners through the service', function () use ($t): void {
    $base = ['fabric' => null, 'pattern_name' => null, 'design_model' => null, 'color' => null, 'size' => null, 'mrp' => '1000.00', 'retail_price' => '1000.00', 'offer_price' => null, 'tax_rate' => '5.00', 'image_path' => 'uploads/products/x.jpg', 'category' => 'Saree'];
    $rows = [['sku' => 'A', 'name' => 'A', 'web_category' => 'Banarasi'] + $base, ['sku' => 'B', 'name' => 'B', 'web_category' => 'Uppada'] + $base, ['sku' => 'C', 'name' => 'C', 'web_category' => "Men's Ethnic Wear"] + $base];
    $file = Tmp::dir('store16_') . '/mock.json';
    file_put_contents($file, json_encode(['products' => $rows, 'stock' => ['A' => 1, 'B' => 1, 'C' => 1], 'banners' => [['title' => 'T', 'image_desktop' => 'uploads/banners/d.jpg', 'image_mobile' => 'uploads/banners/m.jpg', 'link_type' => 'category', 'link_value' => 'Banarasi']]]));
    $service = new CatalogService(new MockErp($file), new CatalogCache(null, 0, new FixedClock()), null, CatalogService::REFRESH_SECONDS, new CatalogCache(null, 0, new FixedClock()));
    \Pratyangi\Web\CatalogLinks::init($service);
    // SF8 (11 Nov): the fixed Figma menu always shows (empty collections open "coming soon"); this replaced STORE16's "only categories with products"
    $menu = \Pratyangi\Web\CatalogLinks::menu();
    $t->same(['WOMEN', 'MEN', 'JEWELLERY'], array_column($menu, 0), 'menu groups in the approved order, all shown');
    $t->ok(in_array(['Uppada', '/collection/uppada'], $menu[0][1], true) && in_array(['Banarasi', '/collection/banarasi'], $menu[0][1], true) && in_array(['Men’s Ethnic Wear', '/collection/men-s-ethnic-wear'], $menu[1][1], true), 'categories with products are in their group');
    $t->same(['T'], array_column($service->banners(), 'title'));
    $t->same([], (new CatalogService(new NotConnectedErp(), new CatalogCache(null, 0, new FixedClock())))->banners(), 'no banner cache / ERP off: no banners, no error');
    \Pratyangi\Web\CatalogLinks::init(null);
    unlink($file);
});

$t->test('FIX3: checkout refuses an item with no tax rate; the total is the prices, the GST inside is per line', function () use ($t): void {
    $erp = new MockErp(dirname(__DIR__) . '/tests/fixtures/mock_erp_notax.json');
    try {
        \Pratyangi\Orders\OrderPricer::price($erp, [['sku' => 'NOTAX-1', 'quantity' => 1]]);
        $t->ok(false, 'priced an item without a tax rate');
    } catch (\Pratyangi\Http\ApiException $e) {
        $t->same(409, $e->status);
    }
    $r = \Pratyangi\Orders\OrderPricer::price($erp, [['sku' => 'TAX-1', 'quantity' => 3]]);
    // 999.99 x 3 = 2999.97 incl. 5%: taxable 2857.114... -> 2857.11, GST inside 142.86; the customer pays 2999.97
    $t->same([299997, 14286, 299997], [$r['itemsTotalPaise'], $r['taxPaise'], $r['totalPaise']]);
    $t->same(14286, $r['lines'][0]['taxPaise'], 'per line');
});

$t->test('FIX3: GST inside 2,599.00 at 5% = 123.76; Telangana CGST 61.88 + SGST 61.88; other states IGST 123.76; odd paisa to SGST (P5, CEO rule)', function () use ($t): void {
    $g = \Pratyangi\Support\Gst::inside(259900, 500);
    $t->same(12376, $g);
    $t->same(247524, 259900 - $g, 'taxable 2,475.24');
    $t->same(['cgst' => 6188, 'sgst' => 6188, 'igst' => 0], \Pratyangi\Support\Gst::split([$g], ' telangana '));
    $t->same(['cgst' => 0, 'sgst' => 0, 'igst' => 12376], \Pratyangi\Support\Gst::split([$g], 'Karnataka'));
    $t->same(['cgst' => 0, 'sgst' => 3, 'igst' => 0], \Pratyangi\Support\Gst::split([1, 1, 1], 'Telangana'), 'rounded per line (odd paisa to SGST, P5), totals = sums of lines');
    $t->same([0, 0], [\Pratyangi\Support\Gst::inside(259900, 0), \Pratyangi\Support\Gst::inside(0, 500)]);
    $t->contains('ERP_TAX_MODE', implode(' ', (function (): array { try { Helpers::config(['ERP_TAX_MODE' => 'exclusive']); return []; } catch (\Throwable $e) { return [$e->getMessage()]; } })()), 'an old "exclusive" setting is refused');
    $t->same('inclusive', Helpers::config()->erpTaxMode, 'default inclusive');
});

$mock = static fn (): MockErp => new MockErp(dirname(__DIR__) . '/tests/fixtures/mock_erp.json');
$q = ['category' => null, 'q' => null, 'limit' => 24, 'cursor' => null];

$t->test('mock fixture through the service: filters, paging, totals', function () use ($t, $mock, $q): void {
    $dir = Helpers::tempDir();
    $service = new CatalogService($mock(), new CatalogCache($dir, 60, new FixedClock()));
    $all = $service->list($q);
    $t->same(5, $all['page']['total'], 'zero-priced and unreadable rows are hidden');
    $t->same(null, $all['page']['nextCursor']);
    $by = array_column($all['page']['products'], null, 'sku');
    $t->same(null, $by['MOCK-DUP-001']['imagePath']);
    $t->same(10, $by['MOCK-SAR-002']['availableQuantity']);
    $t->same(11499, $by['MOCK-SAR-001']['price']);
    $t->same(1199.5, $by['MOCK-KUR-001']['price']);
    $t->same(false, $by['MOCK-KUR-002']['inStock']);
    $page = $service->list(['limit' => 2, 'cursor' => '2'] + $q);
    $t->same([2, 5, '4'], [count($page['page']['products']), $page['page']['total'], $page['page']['nextCursor']]);
    $t->same(2, $service->list(['category' => 'KURTIS'] + $q)['page']['total'], 'category is case-insensitive exact');
    $t->same(1, $service->list(['q' => 'maroon'] + $q)['page']['total'], 'q searches colour');
    $t->same(0, $service->list(['q' => 'mock-'] + $q)['page']['total'], 'q does not search the sku (a typed word must start a word of name, fabric, category or colour)');
    $t->same([], $service->list(['cursor' => '999'] + $q)['page']['products']);
    Helpers::rmTree($dir);
});

$t->test('cache: fresh copy, max-age counts down, stale on ERP failure, cool-down, 503 text', function () use ($t, $mock, $q): void {
    $dir = Helpers::tempDir();
    $clock = new FixedClock();
    $state = new stdClass();
    $state->calls = 0;
    $state->failing = false;
    $erp = new class ($mock(), $state) implements ErpPort {
        public function __construct(private ErpPort $inner, private stdClass $state)
        {
        }

        public function listProducts(?float $deadline = null): array
        {
            $this->state->calls++;
            if ($this->state->failing) {
                throw new ErpException('down', 'unreachable');
            }
            return $this->inner->listProducts($deadline);
        }

        public function getAvailability(array $skus, ?float $deadline = null): array
        {
            return $this->inner->getAvailability($skus, $deadline);
        }

        public function createOrder(array $order): array
        {
            return $this->inner->createOrder($order);
        }

        public function cancelOrder(string $orderNo, bool $refunded): string { return $this->inner->cancelOrder($orderNo, $refunded); }
        public function listBanners(?float $deadline = null): array
        {
            return $this->inner->listBanners($deadline);
        }
    };
    $service = new CatalogService($erp, new CatalogCache($dir, 60, $clock));
    $t->same(60, $service->list($q)['maxAge']);
    $clock->advance(20.5);
    $r = $service->list($q);
    $t->same([1, 39], [$state->calls, $r['maxAge']], 'served from the file, 39 whole seconds left');
    $state->failing = true;
    $clock->advance(40.0); // 60.5 s old: expired
    $r = $service->list($q);
    $t->same([2, 0, 5], [$state->calls, $r['maxAge'], $r['page']['total']], 'stale copy served with no-store');
    $service->list($q);
    $t->same(2, $state->calls, 'cool-down: no new ERP call within 5 s');
    $clock->advance(6.0);
    $service->list($q);
    $t->same(3, $state->calls);
    $clock->advance(700.0); // older than 60 + 600 s
    $e = $t->throws(ApiException::class, fn () => $service->list($q));
    $t->same([503, 'The catalogue is temporarily unavailable. Please try again in a moment.'], [$e->status, $e->getMessage()]);
    Helpers::rmTree($dir);
});

$t->test('ERP off is the "not available yet" 503; ttl 0 never caches', function () use ($t, $mock, $q): void {
    $dir = Helpers::tempDir();
    $off = new CatalogService(new NotConnectedErp(), new CatalogCache($dir, 60, new FixedClock()));
    $e = $t->throws(ApiException::class, fn () => $off->list($q));
    $t->same([503, 'The catalogue is not available yet. Please try again later.'], [$e->status, $e->getMessage()]);
    $zero = new CatalogService($mock(), new CatalogCache($dir, 0, new FixedClock()));
    $t->same(0, $zero->list($q)['maxAge']);
    $t->same(false, is_file($dir . '/catalog.json'));
    Helpers::rmTree($dir);
});

$t->test('unusable cache folder fails open', function () use ($t, $mock, $q): void {
    $file = (string) tempnam(Tmp::base(), 'pfx');
    $service = new CatalogService($mock(), new CatalogCache($file . '/sub', 60, new FixedClock()));
    $t->same(5, $service->list($q)['page']['total']);
    unlink($file);
});

exit($t->finish());
