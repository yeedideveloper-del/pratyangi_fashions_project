<?php
declare(strict_types=1);

// SF1 colour variants. No database. Run: php tests/sf1_colours_test.php (the bag-keying part runs bag.js under node when node is installed)
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Catalog\CatalogMapper;
use Pratyangi\Catalog\Colours;
use Pratyangi\Erp\ErpRowMapper;
use Pratyangi\Erp\MockErp;
use Pratyangi\Http\ApiException;
use Pratyangi\Orders\OrderPricer;

$t = new TestCase('sf1_colours_test');
$row = static fn (array $extra = []): array => $extra + ['sku' => 'S1', 'name' => 'Saree', 'category' => 'Sarees', 'fabric' => null, 'pattern_name' => null, 'design_model' => null, 'color' => null, 'size' => null,
    'mrp' => '2000.00', 'retail_price' => '2000.00', 'offer_price' => null, 'tax_rate' => '5.00', 'image_path' => 'uploads/products/a.jpg'];
$colours = [
    ['id' => 7, 'name' => 'Red', 'hex' => '#ff0000', 'available' => 0, 'photos' => [['url' => 'uploads/products/r.jpg', 'w' => 800, 'h' => 1000, 'is_cover' => true]]],
    ['id' => 8, 'name' => 'Multicolour', 'hex' => null, 'available' => 3, 'photos' => [['url' => 'uploads/products/m2.jpg', 'w' => null, 'h' => null, 'is_cover' => false], ['url' => 'uploads/products/m1.jpg', 'w' => 900, 'h' => 1200, 'is_cover' => true]]],
    ['id' => 'x', 'name' => 'Bad'],
    ['id' => 9, 'name' => 'Evil', 'hex' => 'red;}', 'available' => -2, 'photos' => [['url' => 'https://evil.example/x.jpg'], ['url' => 'uploads/../secret.jpg']]],
];

$t->test('colour parsing: bad rows dropped, hex checked, cover first, unsafe photos dropped', function () use ($t, $colours): void {
    $c = Colours::parse($colours);
    $t->same([7, 8, 9], array_column($c, 'id'));
    $t->same('#FF0000', $c[0]['hex']);
    $t->same(null, $c[1]['hex']);
    $t->same(null, $c[2]['hex']);
    $t->same(0, $c[2]['available']);
    $t->same([], $c[2]['photos']);
    $t->same(['uploads/products/m1.jpg', 'uploads/products/m2.jpg'], array_column($c[1]['photos'], 'url'));
    $t->same(['url' => 'uploads/products/m1.jpg', 'w' => 900, 'h' => 1200], $c[1]['photos'][0]);
    $t->same([], Colours::parse(null));
    $t->same([], Colours::parse('nope'));
});

$t->test('default colour = first with stock; ?colour= wins when it exists', function () use ($t, $colours): void {
    $c = Colours::parse($colours);
    $t->same(8, Colours::pick($c)['id']);
    $t->same(7, Colours::pick($c, 7)['id']);
    $t->same(8, Colours::pick($c, 999)['id']);
    $t->same(null, Colours::pick([]));
});

$t->test('bag/order line key: SKU@id, round trip, plain SKU unchanged', function () use ($t): void {
    $t->same('KM-1@12', Colours::key('KM-1', 12));
    $t->same('KM-1', Colours::key('KM-1', null));
    $t->same(['KM-1', 12], Colours::split('KM-1@12'));
    $t->same(['KM-1', null], Colours::split('KM-1'));
    $t->same(['A@B', null], Colours::split('A@B'));
    $t->same(['KM-1@0', null], Colours::split('KM-1@0'));
});

$t->test('price: effective_price shown, MRP struck only while an offer is active, never a fake "was"', function () use ($t, $row): void {
    $on = ErpRowMapper::map($row(['pricing' => ['mrp' => '2000.00', 'effective_price' => '1500.00', 'offer_active' => true, 'offer_end' => '2026-12-31']]), 'offer-else-retail', 'inclusive');
    $dto = CatalogMapper::toDto($on, 3);
    $t->same([1500, 2000, '2026-12-31'], [$dto['price'], $dto['mrp'], $dto['offerEnd']]);
    $off = ErpRowMapper::map($row(['pricing' => ['mrp' => '2000.00', 'effective_price' => '2000.00', 'offer_active' => false, 'offer_end' => null]]), 'offer-else-retail', 'inclusive');
    $dto = CatalogMapper::toDto($off, 3);
    $t->same([2000, 2000, null], [$dto['price'], $dto['mrp'], $dto['offerEnd']]);
    // inactive offer but an MRP higher than the price: no strike-through
    $odd = ErpRowMapper::map($row(['pricing' => ['mrp' => '2500.00', 'effective_price' => '2000.00', 'offer_active' => false, 'offer_end' => '2026-12-31']]), 'offer-else-retail', 'inclusive');
    $dto = CatalogMapper::toDto($odd, 3);
    $t->same([2000, 2000, null], [$dto['price'], $dto['mrp'], $dto['offerEnd']]);
    // no pricing at all: the old rules
    $old = CatalogMapper::toDto(ErpRowMapper::map($row(['offer_price' => '1800.00']), 'offer-else-retail', 'inclusive'), 3);
    $t->same([1800, 2000, null, []], [$old['price'], $old['mrp'], $old['offerEnd'], $old['colours']]);
});

$t->test('catalogue item: stock = colours, cover = first available colour; no colours = as before', function () use ($t, $row, $colours): void {
    $dto = CatalogMapper::toDto(ErpRowMapper::map($row(['colours' => $colours]), 'offer-else-retail', 'inclusive'), 99);
    $t->same([true, 3, 'uploads/products/m1.jpg'], [$dto['inStock'], $dto['availableQuantity'], $dto['imagePath']]);
    $all = CatalogMapper::toDto(ErpRowMapper::map($row(['colours' => [$colours[0]], 'sold_out' => true]), 'offer-else-retail', 'inclusive'), 99);
    $t->same([false, 0], [$all['inStock'], $all['availableQuantity']]);
    $plain = CatalogMapper::toDto(ErpRowMapper::map($row(), 'offer-else-retail', 'inclusive'), 5);
    $t->same([true, 5, 'uploads/products/a.jpg', []], [$plain['inStock'], $plain['availableQuantity'], $plain['imagePath'], $plain['colours']]);
});

$t->test('mock ERP fixture: 2 colours (1 sold out), per-colour stock, pricer names the colour, refuses a foreign colour', function () use ($t): void {
    $erp = new MockErp(__DIR__ . '/fixtures/mock_erp.json');
    $stock = $erp->getAvailability(['MOCK-SAR-001']);
    $t->same([4, 4, 0], [$stock['MOCK-SAR-001'], $stock['MOCK-SAR-001@101'], $stock['MOCK-SAR-001@102']]);
    $priced = OrderPricer::price($erp, [['sku' => 'MOCK-SAR-001@101', 'quantity' => 1], ['sku' => 'MOCK-SAR-001@102', 'quantity' => 2], ['sku' => 'MOCK-SAR-002', 'quantity' => 1]]);
    $t->same(['MOCK-SAR-001@101', 'MOCK-SAR-001@102', 'MOCK-SAR-002'], array_column($priced['lines'], 'sku'), 'same product, two colours = two lines');
    $t->same('Kanjivaram Silk Saree (Maroon)', $priced['lines'][0]['name']);
    $t->same(1149900, $priced['lines'][0]['unitPricePaise']);
    try {
        OrderPricer::price($erp, [['sku' => 'MOCK-SAR-001@555', 'quantity' => 1]]);
        $t->ok(false, 'a colour of another product must be refused');
    } catch (ApiException $e) {
        $t->ok($e->status === 400 || $e->status === 422, 'refused with ' . $e->status);
    }
});

$t->test('bag.js keying: same product, other colour = separate line; colour name kept through quantity changes', function () use ($t): void {
    $node = is_file('C:\Program Files\nodejs\node.exe') ? 'C:\Program Files\nodejs\node.exe' : '';
    if ($node === '') {
        $t->ok(true, 'SKIPPED: node not installed');
        return;
    }
    $js = 'var store={};globalThis.localStorage={getItem:k=>k in store?store[k]:null,setItem:(k,v)=>{store[k]=String(v)}};globalThis.Event=function(){};globalThis.dispatchEvent=()=>{};'
        . 'require(' . json_encode(realpath(__DIR__ . '/../public/assets/bag.js')) . ');var B=globalThis.PratyangiBag;'
        . 'B.add("S1@7",{colourId:7,colourName:"Red",hex:"#FF0000"});B.add("S1@8",{colourId:8,colourName:"Blue",hex:"bad"});B.add("S1@7");B.setQuantity("S1@8",3);B.add("S2");'
        . 'process.stdout.write(JSON.stringify(B.read().lines));';
    $file = (getenv('PF_TMP_DIR') ?: 'E:/Testing fashion store/.tmp') . '/sf1_bag_' . getmypid() . '.js';
    file_put_contents($file, $js);
    try {
        $proc = proc_open([$node, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($proc);
    } finally {
        @unlink($file);
    }
    $t->same('[{"id":"S1@7","quantity":2,"colourId":7,"colourName":"Red","hex":"#FF0000"},{"id":"S1@8","quantity":3,"colourId":8,"colourName":"Blue","hex":""},{"id":"S2","quantity":1}]', $out);
});

exit($t->finish());
