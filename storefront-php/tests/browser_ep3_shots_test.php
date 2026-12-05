<?php
declare(strict_types=1);

// NEEDS MySQL (throwaway, tests/lib/DbGuard.php), Chrome and the EP3 scratch ERP on 127.0.0.1:8095 (ERP tests\local_erp_ep3.ps1 + flow).
// Run: tools\run_db.ps1 -Only browser_ep3_shots_test
// The shop (BrowserRig, real ERP) against the scratch ERP: saree tiles on home + in the hamburger WOMEN menu, a tile opens the
// product page with that piece's colour, a piece marked SOLD in the ERP is gone on the next load. Screenshots of the home row and the
// open hamburger at 320, 390, 1280 into dist\ep3_screens\. The ERP piece status is put back at the end. Exit 0 = all checks passed.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$t = new TestCase('browser_ep3_shots_test');
$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
DbGuard::connect();
$erpCfg = require 'E:/Testing fashion store/.tmp/erp_ep3/config.php'; // TEST-ONLY config written by local_erp_ep3.ps1; values never printed
if (!str_ends_with($erpCfg['db']['name'], '_test') || (int) $erpCfg['db']['port'] !== 3399) { exit("refusing: not the EP3 test ERP\n"); }
$erpDb = new PDO("mysql:host=127.0.0.1;port=3399;dbname={$erpCfg['db']['name']};charset=utf8mb4", $erpCfg['db']['user'], $erpCfg['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$colour = static fn (string $sku): int => (int) $erpDb->query("SELECT ps.colour_id FROM product_serials ps JOIN products p ON p.id = ps.product_id WHERE p.sku = " . $erpDb->quote($sku))->fetchColumn();
[$cA, $cB, $cC] = [$colour('EP3-A'), $colour('EP3-B'), $colour('EP3-C')];

$out = dirname(__DIR__) . '/dist/ep3_screens';
if (!is_dir($out) && !mkdir($out, 0775, true)) { exit("cannot create the output folder\n"); }
$tmp = Tmp::dir('pf_ep3s_');
$router = BrowserRig::router($tmp);
$port = 8436;
$server = BrowserRig::serve($router, $port, ['PF_CC_ERP_URL' => 'http://127.0.0.1:8095', 'PF_CC_ERP_KEY' => $erpCfg['api']['catalogue_key'], 'PF_CC_ERP_OKEY' => $erpCfg['api']['order_ingest_key'], 'PF_CC_AI' => 'false']); // EP3e: screenshots with AI try-on OFF (as live)
$get = static function (string $path) use ($port): array {
    $body = @file_get_contents('http://127.0.0.1:' . $port . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60]]));
    return [preg_match('#\s(\d{3})\s#', $http_response_header[0] ?? '', $m) ? (int) $m[1] : 0, (string) $body];
};
$section = static function (string $b): string { $i = strpos($b, 'id="categories"'); return $i === false ? '' : substr($b, $i, strpos($b, '</section>', $i) - $i); }; // the tiles row only: a sold design stays in New Arrivals as "sold out" (CAT3)
$womenMenu = static function (string $b): string { $i = strpos($b, '<h2>WOMEN</h2>'); return $i === false ? '' : substr($b, $i, strpos($b, '</div>', $i) - $i); };
$hrefA = '/product?sku=EP3-A&amp;colour=' . $cA; $hrefB = '/product?sku=EP3-B&amp;colour=' . $cB;
$restore = null;
try {
    $t->test('home + hamburger show the available saree pieces (A, B), not the sold one (C), in ERP order; category tile kept', function () use ($t, $get, $womenMenu, $section, $hrefA, $hrefB): void {
        [$st, $b] = $get('/');
        $t->same(200, $st);
        $t->contains('<h2>Shop Our Sarees</h2>', $b);
        $t->ok(!str_contains($b, '<h2>Shop by Category</h2>'), 'never both');
        $t->contains('aria-label="Browse Banarasi"', $b);
        $t->ok(strpos($b, $hrefA) !== false && strpos($b, $hrefA) < strpos($b, $hrefB), 'A before B (Order 2, 3)');
        $t->ok(!str_contains($section($b), 'sku=EP3-C') && !str_contains($womenMenu($b), 'sku=EP3-C'), 'sold piece hidden');
        $w = $womenMenu($b);
        $t->contains('class="pf_menuSarees', $w);
        $t->ok(!str_contains($b, 'Featured Sarees') && !str_contains($b, '<h2>MEN</h2>') && str_contains($b, 'data-pf-trysoon') && stripos($b, 'coming soon') === false, 'EP3f: no label, WOMEN only; AI try-on OFF = popup hooks, no Coming soon');
        $t->ok(str_contains($w, $hrefA) && str_contains($w, $hrefB) && !str_contains($w, 'Browse Banarasi'), 'menu: the 2 pieces only');
    });
    $t->test('tile click target: product page 200 with that piece\'s colour selected', function () use ($t, $get, $cA, $cB): void {
        foreach (['EP3-A' => $cA, 'EP3-B' => $cB] as $sku => $c) {
            [$st, $b] = $get('/product?sku=' . $sku . '&colour=' . $c);
            $t->same(200, $st, $sku);
            $t->contains('data-pf="add-product" data-sku="' . $sku . '" data-colour-id="' . $c . '"', $b);
        }
    });
    $t->test('images on home load (no broken image)', function () use ($t, $get): void {
        [, $b] = $get('/');
        preg_match_all('#src="(/img\?src=uploads%2F(?:sarees|products)[^"]+)"#', $b, $m);
        $t->ok(count($m[1]) >= 3, 'tile pictures present');
        foreach (array_unique(array_map('html_entity_decode', $m[1])) as $src) {
            $h = @get_headers('http://127.0.0.1:' . $GLOBALS['port'] . $src, true);
            $type = is_array($h['Content-Type'] ?? null) ? end($h['Content-Type']) : (string) ($h['Content-Type'] ?? '');
            $t->ok(str_contains((string) ($h[0] ?? ''), ' 200') && str_starts_with($type, 'image/'), "$src " . ($h[0] ?? '') . " $type");
        }
    });

    // EP3f screenshots (5 pieces, AI try-on OFF): name => [JS run in the page, widths]. Animations off so each shot shows the finished state.
    $still = 'q("head").insertAdjacentHTML("beforeend","<style>*{transition:none!important;animation:none!important}.pf_rise{opacity:1!important;transform:none!important}</style>");';
    $add = 'q("#arrivals").scrollIntoView({block:"start"});q("[data-pf=add-to-bag]").click();';
    $shots = ['home' => [$still, [390, 1280]], 'hamburger' => [$still . 'q("[data-pf=shop-toggle]").click();', [320, 390]], 'search-panel' => [$still . 'q("[data-pf=search-open]").click();', [390]],
        'ai-popup' => [$still . 'q("[data-pf-trysoon]").click();', [390]], 'cart-popup' => [$still . $add, [390]], 'cart-toast' => [$still . 'setTimeout(()=>{' . $add . '},6500);', [1280]]]; // the toast hides after 3 s: click late so the shot (at the end of Chrome's time budget) still shows it
    $shoot = static function () use ($t, $shots, $tmp, $out, $chrome, $port): void {
    foreach ($shots as $name => [$js, $widths]) {
        foreach ($widths as $width) {
            $height = $width >= 768 ? 800 : 780;
            file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0;background:#888"><style>html{overflow:hidden}</style><iframe id="f" src="/" width="' . $width . '" height="' . $height . '" style="border:0;display:block"></iframe><script>'
                . 'const q=s=>document.getElementById("f").contentDocument.querySelector(s);document.getElementById("f").onload=()=>setTimeout(()=>{const a=q("[data-pf=cookie-accept]");if(a)a.click();' . $js . '},1500);</script>');
            $file = $out . '/' . $name . '-' . $width . '.png';
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=9000', '--window-size=' . $width . ',' . $height,
                '--screenshot=' . $file, 'http://127.0.0.1:' . $port . '/__w'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            Tmp::track($p); stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); Tmp::kill($p);
            $t->test("screenshot $name-$width", function () use ($t, $file): void { $t->ok(is_file($file) && filesize($file) > 5000, basename($file)); });
        }
    }
    };
    $t->test('2 pieces: text links in the menu, no pictures, no Coming soon tag text', function () use ($t, $get, $womenMenu): void { $w = $womenMenu($get('/')[1]); $t->ok(str_contains($w, 'class="pf_menuSarees') && !str_contains($w, '<img') && str_contains($w, '>Red Banarasi</a>') && !str_contains($w, 'Coming soon'), 'text only'); });
    $erpDb->exec("INSERT INTO product_serials(serial_barcode,product_id,batch_id,location_id,status,colour_id) SELECT CONCAT('SER-EP3X-', n.i), ps.product_id, ps.batch_id, ps.location_id, 'AVAILABLE', ps.colour_id FROM product_serials ps JOIN (SELECT 1 i UNION ALL SELECT 2 UNION ALL SELECT 3) n WHERE ps.serial_barcode = 'SER-EP3-B-001'");
    $erpDb->exec("INSERT INTO shop_saree_tiles(name,image,link_type,link_value,serial_id,sort_order,is_active) SELECT CONCAT('Uppada ', RIGHT(serial_barcode, 1)), 'uploads/sarees/s_ep3a.jpg', 'saree', serial_barcode, id, 10, 1 FROM product_serials WHERE serial_barcode LIKE 'SER-EP3X-%'");
    try {
        $t->test('5 pieces: 5 text links in the menu', function () use ($t, $get, $womenMenu): void { $w = $womenMenu($get('/')[1]); $t->same(5, substr_count($w, 'sku=EP3-'), '5 pieces'); $t->ok(!str_contains($w, '<img'), 'no pictures'); });
        $shoot();

    } finally {
        $erpDb->exec("DELETE FROM shop_saree_tiles WHERE link_value LIKE 'SER-EP3X-%'");
        $erpDb->exec("DELETE FROM product_serials WHERE serial_barcode LIKE 'SER-EP3X-%'");
    }

    $t->test('piece A marked SOLD in the ERP: gone from home + menu on the next load, B moves up', function () use ($t, $get, $erpDb, $hrefA, $hrefB, $womenMenu, $section, &$restore): void {
        $erpDb->exec("UPDATE product_serials SET status = 'SOLD' WHERE serial_barcode = 'SER-EP3-A-001'");
        $restore = static fn () => $erpDb->exec("UPDATE product_serials SET status = 'AVAILABLE' WHERE serial_barcode = 'SER-EP3-A-001'");
        [$st, $b] = $get('/');
        $t->same(200, $st);
        $t->ok(!str_contains($section($b), 'sku=EP3-A'), 'A gone');
        $t->contains($hrefB, $section($b));
        $t->ok(str_contains($womenMenu($b), $hrefB) && !str_contains($womenMenu($b), 'sku=EP3-A'), 'menu: only B');
    });
} finally {
    if ($restore) { $restore(); }
    Tmp::kill($server);
}
exit($t->finish());
