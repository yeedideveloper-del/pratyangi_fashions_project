<?php
declare(strict_types=1);

// No database, no network. Run: php tests/p19_links_test.php
// p19: home rows let a vertical swipe scroll the page (1); 0-product categories show disabled, hidden ones stay out (4); /p/ short codes (8).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Catalog\CatalogCache;
use Pratyangi\Catalog\CatalogService;
use Pratyangi\Erp\ErpPort;
use Pratyangi\Erp\MockErp;
use Pratyangi\Web\CatalogLinks;

$t = new TestCase('p19_links_test');

$t->test('1: home rows do not swallow a vertical swipe', function () use ($t): void {
    $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/site.css');
    $t->ok(preg_match('/\.YnyroG_collectionRow \.YnyroG_productGrid, \.YnyroG_categoryTrack[^{]*\{[^}]*overflow-y: hidden;[^}]*touch-action: pan-x pan-y;/', $css) === 1, 'rows: overflow-y hidden + pan-x pan-y');
});

$erp = new class (new MockErp(dirname(__DIR__) . '/tests/fixtures/mock_erp.json')) implements ErpPort {
    public function __construct(private ErpPort $inner)
    {
    }
    public function listProducts(?float $deadline = null): array { return $this->inner->listProducts($deadline); }
    public function getAvailability(array $skus, ?float $deadline = null): array { return $this->inner->getAvailability($skus, $deadline); }
    public function createOrder(array $order): array { return $this->inner->createOrder($order); }
    public function listBanners(?float $deadline = null): array { return $this->inner->listBanners($deadline); }
    public function cancelOrder(string $orderNo, bool $refunded): string { return $this->inner->cancelOrder($orderNo, $refunded); }
    public function listCategories(?float $deadline = null): array
    {
        return [['name' => 'Uppada', 'slug' => 'uppada', 'group' => 'Women', 'visible' => true, 'count' => 3],
            ['name' => 'Gadwal', 'slug' => 'gadwal', 'group' => 'Women', 'visible' => true, 'count' => 0],
            ['name' => 'Secret', 'slug' => 'secret', 'group' => 'Women', 'visible' => false, 'count' => 5]];
    }
};
$clock = new FixedClock();
CatalogLinks::init(new CatalogService($erp, new CatalogCache(null, 60, $clock), null, 5.0, null, null, new CatalogCache(null, 60, $clock)));

$t->test('4: 0-product category shown disabled, hidden one left out', function () use ($t): void {
    $t->same([['WOMEN', [['Uppada', '/collection/uppada'], ['Gadwal', '']]]], CatalogLinks::menu());
    $t->same(' aria-disabled="true" data-pf-soon', CatalogLinks::hrefAttr(CatalogLinks::menuLink('Gadwal')), 'not clickable, no link');
    $t->same(' href="/collection/uppada"', CatalogLinks::hrefAttr(CatalogLinks::menuLink('Uppada')));
    $t->ok(CatalogLinks::shown('Gadwal') && !CatalogLinks::shown('Secret'), 'Gadwal shown, Secret hidden');
});

$t->test('8: short code -> product page (+colour), <= 30 chars', function () use ($t, $erp): void {
    $p = (new CatalogService($erp, new CatalogCache(null, 60, new FixedClock())))->allProducts()[0];
    $code = CatalogLinks::shortCode((string) $p['sku']);
    $t->same(30, strlen('https://pratyangi.com/p/' . $code));
    $t->same(CatalogLinks::productHref((string) $p['sku']), CatalogLinks::fromShortCode($code));
    $t->same(null, CatalogLinks::fromShortCode('zzzzzz'));
    $t->same(null, CatalogLinks::fromShortCode('../x'));
});

exit($t->finish());
