<?php
declare(strict_types=1);

// v54f: custom home sections from the ERP. No database, no real ERP: the fake ERP (php -S) answers api/catalog_home_sections.php.
// Run: php tests/home_sections_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/FakeErp.php';

use Pratyangi\Erp\ErpClient;

$t = new TestCase('home_sections_test');
$fake = new FakeErp();
$fake->start();
register_shutdown_function(static fn () => $fake->stop());
$fake->flag('stock_ok'); // every fake saree is in stock

$item = static fn (string $sku, int $colour = 1): array => ['sku' => $sku, 'colour' => $colour];
$set = static function (array $sections) use ($fake): void {
    file_put_contents($fake->dir . '/home_sections.json', json_encode(['ok' => true, 'sections' => $sections]));
};
$home = static function (string $key = FakeErp::KEY) use ($fake): string {
    $config = Helpers::config(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $fake->baseUrl(), 'ERP_CATALOG_KEY' => $key, 'CATALOG_CACHE_SECONDS' => '0']);
    $app = Helpers::app($config, null, null, new ErpClient($fake->baseUrl(), $key, null, 'offer-else-retail', 'exclusive', 3000));
    return $app->handle(Helpers::request('GET', '/'))->body();
};
$section = static fn (string $title, array $items, int $total = 0, string $sub = ''): array => ['id' => 1, 'title' => $title, 'subtitle' => $sub, 'total' => $total ?: count($items), 'items' => $items];

$t->test('no sections or no file: no home section markup', function () use ($t, $home): void {
    $t->ok(!str_contains($home(), 'pf_homeSection'));
});

$t->test('sections render after the first row, same cards, subtitle, View all only when there are more', function () use ($t, $home, $set, $item, $section): void {
    $set([
        $section('Festive Collection', [$item('FAKE-1'), $item('FAKE-2')], 2, 'Diwali picks'),
        $section('Wedding Picks', [$item('FAKE-1'), $item('FAKE-4'), $item('NOT-IN-SHOP')], 5),
    ]);
    $b = $home();
    $t->contains('<h2>Festive Collection</h2>', $b);
    $t->contains('<p class="pf_homeSub">Diwali picks</p>', $b);
    $t->contains('<h2>Wedding Picks</h2>', $b);
    $t->ok(strpos($b, 'id="new-arrivals-row"') < strpos($b, '<h2>Festive Collection</h2>') && strpos($b, '<h2>Festive Collection</h2>') < strpos($b, '<h2>Wedding Picks</h2>'), 'after New Arrivals, in order');
    $f = substr($b, strpos($b, 'id="home-section-1"'), strpos($b, 'id="home-section-2"') - strpos($b, 'id="home-section-1"'));
    $t->same(2, substr_count($f, 'class="JEjkwq_card'), 'two cards in the first section');
    $t->ok(!str_contains($f, 'View all'), 'nothing more: no View all');
    $w = substr($b, strpos($b, 'id="home-section-2"'));
    $t->contains('View all', $w);
    $t->same(2, substr_count(substr($w, 0, strpos($w, '</section>')), 'class="JEjkwq_card'), 'unknown SKU dropped');
});

$t->test('a section left with fewer than 2 cards is not shown', function () use ($t, $home, $set, $item, $section): void {
    $set([$section('Lonely', [$item('FAKE-1'), $item('NOT-IN-SHOP')])]);
    $t->ok(!str_contains($home(), 'Lonely'));
});

$t->test('bad data dropped (no colour, text colour, empty title); endpoint down or wrong key: page as before', function () use ($t, $home, $set, $item, $section, $fake): void {
    $set([$section('Bad', [['sku' => 'FAKE-1', 'colour' => 0], ['sku' => 'FAKE-2', 'colour' => '1']]), $section('', [$item('FAKE-1'), $item('FAKE-2')])]);
    $t->ok(!str_contains($home(), 'pf_homeSection'));
    $set([$section('Festive Collection', [$item('FAKE-1'), $item('FAKE-2')])]);
    $t->ok(!str_contains($home('wrong-key-wrong-key-wrong-key-wrong'), 'pf_homeSection'), 'refused key');
    $fake->flag('fail');
    $t->ok(!str_contains($home(), 'pf_homeSection'), 'endpoint down (500)');
    $fake->flag('fail', false);
});

exit($t->finish());
