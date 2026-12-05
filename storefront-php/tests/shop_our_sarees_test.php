<?php
declare(strict_types=1);

// p25: "Shop Our Sarees" from the ERP. No database, no real ERP: a fake ERP (php -S) answers api/catalog_shop_sarees.php.
// Run: php tests/shop_our_sarees_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/FakeErp.php';

use Pratyangi\Erp\ErpClient;

$t = new TestCase('shop_our_sarees_test');
$fake = new FakeErp();
$fake->start();
register_shutdown_function(static fn () => $fake->stop());

$tile = static fn (string $name, string $type, string $value, string $img = 'uploads/sarees/s_1.jpg'): array => ['name' => $name, 'image_url' => $img, 'link' => ['type' => $type, 'value' => $value]];
$set = static function (array $body) use ($fake): void {
    file_put_contents($fake->dir . '/sarees.json', json_encode($body));
};
$home = static function (string $key = FakeErp::KEY) use ($fake): string {
    $config = Helpers::config(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $fake->baseUrl(), 'ERP_CATALOG_KEY' => $key, 'CATALOG_CACHE_SECONDS' => '0']);
    $app = Helpers::app($config, null, null, new ErpClient($fake->baseUrl(), $key, null, 'offer-else-retail', 'exclusive', 3000));
    return $app->handle(Helpers::request('GET', '/'))->body();
};
$old = 'Shop by Category';

$t->test('section off (or never set): the old "Shop by Category" exactly', function () use ($t, $home, $old): void {
    $b = $home();
    $t->contains($old, $b);
    $t->ok(!str_contains($b, 'uploads%2Fsarees'), 'no ERP tiles');
});

$t->test('active: ERP title + tiles in the same card style, one per link type, in order; bad tiles dropped', function () use ($t, $home, $set, $tile, $old): void {
    $set(['ok' => true, 'active' => true, 'title' => 'Our Sarees', 'tiles' => [
        $tile('Banarasi Silk', 'category', 'Banarasi', 'uploads/sarees/s_a.jpg'),
        $tile('Silk Sarees', 'fabric', 'Silk', 'uploads/sarees/s_b.png'),
        $tile('Wedding Wear', 'occasion', 'Wedding', 'uploads/sarees/s_c.webp'),
        $tile('Bad path', 'fabric', 'Silk', '../x.jpg'),
        $tile('Bad type', 'url', 'http://evil.example', 'uploads/sarees/s_d.jpg'),
    ]]);
    $b = $home();
    $t->contains('<h2>Our Sarees</h2>', $b);
    $t->ok(!str_contains($b, $old) && !str_contains($b, 'Browse Uppada'), 'old categories gone');
    $t->same(3, substr_count($b, 'class="YnyroG_categoryCard"'), 'three good tiles only');
    $t->contains('href="/new-arrivals?fabric=Silk"', $b);
    $t->contains('href="/new-arrivals?occasion=Wedding"', $b);
    $t->contains('Browse Banarasi Silk', $b);
    $t->ok(preg_match('/aria-label="Browse Banarasi Silk"/', $b) === 1 && strpos($b, 'Banarasi Silk') < strpos($b, 'Wedding Wear'), 'order kept');
    $t->contains('src=uploads%2Fsarees%2Fs_a.jpg', str_replace('/img?', '', $b));
    $t->contains('YnyroG_leftArrow', $b);
    $t->ok(!str_contains($b, 'evil.example') && !str_contains($b, '../x.jpg'), 'nothing unsafe');
});

$t->test('inactive, no tiles, endpoint down, refused key: the old section', function () use ($t, $home, $set, $tile, $fake, $old): void {
    $set(['ok' => true, 'active' => false, 'title' => 'Our Sarees', 'tiles' => [$tile('A', 'fabric', 'Silk')]]);
    $t->contains($old, $home());
    $set(['ok' => true, 'active' => true, 'title' => 'Our Sarees', 'tiles' => []]);
    $t->contains($old, $home());
    $set(['ok' => true, 'active' => true, 'title' => 'Our Sarees', 'tiles' => [$tile('A', 'fabric', 'Silk')]]);
    $t->contains($old, $home('wrong-key-wrong-key-wrong-key-wrong'), 'refused key');
    $fake->flag('fail');
    $t->contains($old, $home(), 'endpoint down (500)');
    $t->ok(!str_contains($home(), '<h2>Our Sarees</h2>'));
    $fake->flag('fail', false);
});

$t->test('links: ?fabric= and ?occasion= listings (match = products, no match = the empty state); category link is an existing page', function () use ($t, $fake): void {
    $config = Helpers::config(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $fake->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'CATALOG_CACHE_SECONDS' => '0']);
    $app = Helpers::app($config, null, null, new ErpClient($fake->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 3000));
    $get = static fn (string $u) => $app->handle(Helpers::request('GET', $u));
    $all = $get('/new-arrivals');
    $t->same(200, $all->status());
    $t->contains('data-sku=', $all->body());
    $fab = $get('/new-arrivals?fabric=Silk');
    $t->same(200, $fab->status());
    $t->contains('data-sku=', $fab->body());
    $occ = $get('/new-arrivals?occasion=NoSuchOccasion');
    $t->same(200, $occ->status());
    $t->ok(!str_contains($occ->body(), 'data-sku='), 'no product');
    $t->contains('No products are available right now', $occ->body());
    $t->same(200, $get('/collection/sarees')->status());
});
// EP3: saree piece tiles
$saree = static fn (string $name, string $sku, $colour, string $img = 'uploads/sarees/s_p.jpg'): array => ['name' => $name, 'image_url' => $img, 'link' => ['type' => 'saree', 'value' => $sku, 'colour' => $colour]];
$menu = static function (string $b): string { // the WOMEN group of the hamburger
    $i = strpos($b, '<h2>WOMEN</h2>');
    return $i === false ? '' : substr($b, $i, strpos($b, '</div>', $i) - $i);
};

$t->test('EP3 home: saree tile = product page with its colour; bad saree tiles dropped; old tiles unchanged', function () use ($t, $home, $set, $tile, $saree): void {
    $set(['ok' => true, 'active' => true, 'title' => 'Shop Our Sarees', 'tiles' => [
        $saree('Red Kanchi', 'FAKE-1', 7),
        $tile('Silk Sarees', 'fabric', 'Silk', 'uploads/sarees/s_b.png'),
        $saree('No colour', 'FAKE-1', null), $saree('Zero colour', 'FAKE-1', 0), $saree('Text colour', 'FAKE-1', '7'), $saree('No sku', '', 7),
    ]]);
    $b = $home();
    $t->same(2, substr_count($b, 'class="YnyroG_categoryCard"'), 'only the good saree + the fabric tile');
    $t->contains('href="/product?sku=FAKE-1&amp;colour=7"', $b);
    $t->contains('href="/new-arrivals?fabric=Silk"', $b);
    $t->ok(strpos($b, 'Red Kanchi') < strpos($b, 'Silk Sarees'), 'ERP order kept');
    $t->ok(!str_contains($b, 'Shop by Category'), 'never both sections');
});

$t->test('EP3 home: first 10 tiles only; hamburger WOMEN: first 20 saree pieces, other groups untouched', function () use ($t, $home, $set, $tile, $saree, $menu): void {
    $tiles = [$tile('Banarasi', 'category', 'Banarasi')];
    for ($i = 1; $i <= 25; $i++) { $tiles[] = $saree("Piece $i", 'FAKE-1', $i); }
    $set(['ok' => true, 'active' => true, 'title' => 'Shop Our Sarees', 'tiles' => $tiles]);
    $b = $home();
    $t->same(10, substr_count($b, 'class="YnyroG_categoryCard"'), 'home: 10');
    $t->contains('Browse Piece 9', $b);
    $t->ok(!str_contains($b, 'Browse Piece 10"'), 'home: the 11th tile is not shown');
    $w = $menu($b);
    $t->same(1, substr_count($w, 'class="pf_menuSarees'), 'one saree block in WOMEN');
    $t->same(20, substr_count($w, 'colour='), 'menu: 20 pieces, category tile not in it');
    $t->ok(!str_contains($w, '<img') && str_contains($w, '>Piece 1</a>'), 'menu: text links, no pictures');
    $t->ok(!str_contains($b, 'Featured Sarees') && !str_contains($b, '<h2>MEN</h2>') && !str_contains($b, '<h2>JEWELLERY</h2>'), 'EP3f: no label, WOMEN + ACCOUNT only');
    preg_match('#<ul class="pf_menuSarees" aria-label="Sarees">(.*?)</ul>#s', $b, $mm); preg_match('#<ul class="pf_searchSarees">(.*?)</ul>#s', $b, $sm);
    $t->ok(($mm[1] ?? 'a') === ($sm[1] ?? 'b'), 'EP3f: the search panel shows the same 20 links, same order');
    $t->ok(!str_contains((string) strstr($b, 'data-pf="search-popular"'), '<a href="/new-arrivals?fabric') || str_contains((string) strstr($b, 'data-pf="search-popular"'), '<div hidden>'), 'EP3f: collection links only in the hidden typing index');
    $t->contains('href="/product?sku=FAKE-1&amp;colour=20"', $w);
    $t->ok(!str_contains($w, 'colour=21"'), 'menu: the 21st is not shown');
    $t->same(1, substr_count($b, 'class="pf_menuSarees'), 'only in WOMEN');
});

$t->test('EP3f hamburger + search: no pieces (off, no saree tiles, ERP down) = one "View all sarees" link, never an empty block', function () use ($t, $home, $set, $tile, $saree, $fake): void {
    $all = '';
    $set(['ok' => true, 'active' => false, 'title' => 'S', 'tiles' => [$saree('A', 'FAKE-1', 1)]]);
    $all = '<li><a href="/new-arrivals">View all sarees</a></li></ul>';
    $t->ok(substr_count($home(), $all) === 2 && !str_contains($home(), 'colour='), 'section off: View all sarees in the menu and the search panel');
    $set(['ok' => true, 'active' => true, 'title' => 'S', 'tiles' => [$tile('A', 'fabric', 'Silk')]]);
    $t->same(2, substr_count($home(), $all), 'no saree tiles: View all sarees');
    $set(['ok' => true, 'active' => true, 'title' => 'S', 'tiles' => [$saree('A', 'FAKE-1', 1)]]);
    $fake->flag('fail');
    $b = $home();
    $t->ok(substr_count($b, $all) === 2 && str_contains($b, 'Shop by Category') && str_contains($b, '<h2>WOMEN</h2>'), 'ERP down: menu + Shop by Category, View all sarees');
    $t->ok(!preg_match('/(Fatal error|Warning|Notice|Deprecated):/', $b), 'no PHP error text');
    $fake->flag('fail', false);
});

$t->test('EP3 link target: the saree product page answers 200', function () use ($t, $fake): void {
    $config = Helpers::config(['ERP_MODE' => 'http', 'ERP_BASE_URL' => $fake->baseUrl(), 'ERP_CATALOG_KEY' => FakeErp::KEY, 'CATALOG_CACHE_SECONDS' => '0']);
    $app = Helpers::app($config, null, null, new ErpClient($fake->baseUrl(), FakeErp::KEY, null, 'offer-else-retail', 'exclusive', 3000));
    $r = $app->handle(Helpers::request('GET', '/product?sku=FAKE-1&colour=7'));
    $t->same(200, $r->status());
    $t->contains('data-sku="FAKE-1"', $r->body());
});

$t->test('EP3 storefront v50 (live) skips link_type "saree" without error and keeps the old tiles', function () use ($t, $set, $tile, $saree, $fake): void {
    $set(['ok' => true, 'active' => true, 'title' => 'Shop Our Sarees', 'tiles' => [$saree('Piece', 'FAKE-1', 3), $tile('Silk Sarees', 'fabric', 'Silk')]]);
    $p = proc_open([PHP_BINARY, __DIR__ . '/fixtures/v50/run_client.php', $fake->baseUrl(), FakeErp::KEY], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])]; fclose($pipes[1]); fclose($pipes[2]); $rc = proc_close($p);
    $j = json_decode($out[0], true);
    $t->same(0, $rc, 'exit 0');
    $t->same([['name' => 'Silk Sarees', 'image' => 'uploads/sarees/s_1.jpg', 'type' => 'fabric', 'value' => 'Silk']], $j['tiles'] ?? null, 'saree skipped, fabric kept: ' . implode(' ', $out));
});
exit($t->finish());
