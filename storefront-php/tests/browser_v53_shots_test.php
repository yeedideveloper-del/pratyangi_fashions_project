<?php
declare(strict_types=1);

// NEEDS MySQL (throwaway, tests/lib/DbGuard.php) and Chrome. Run: tools\run_db.ps1 -Only browser_v53_shots_test
// v53: home with the no-repeat rows (shop's mock ERP), full page at 390 + 1280 into dist\v53_screens\. Exit 0 = both shots made, no card repeats.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$t = new TestCase('browser_v53_shots_test');
$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
DbGuard::connect();
$out = dirname(__DIR__) . '/dist/v53_screens';
if (!is_dir($out) && !mkdir($out, 0775, true)) { exit("cannot create the output folder\n"); }
$tmp = Tmp::dir('pf_v53s_');
$port = 8437;
$server = BrowserRig::serve(BrowserRig::router($tmp), $port, ['PF_CC_AI' => 'false']);
try {
    $t->test('home: 200, no product card repeats across rows', function () use ($t, $port): void {
        $b = (string) @file_get_contents('http://127.0.0.1:' . $port . '/', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 60]]));
        $t->contains('id="new-arrivals-row"', $b);
        $seen = [];
        foreach (array_slice(explode('<section', (string) strstr($b, 'id="arrivals"')), 0) as $sec) { // a card has several links to its product: unique per section
            preg_match_all('#href="/product\?sku=([^"&]+)#', $sec, $m);
            foreach (array_unique($m[1]) as $sku) { $seen[$sku] = ($seen[$sku] ?? 0) + 1; }
        }
        $t->same([], array_keys(array_filter($seen, static fn (int $n): bool => $n > 1)), 'no SKU in two sections');
    });
    foreach ([390 => 4200, 1280 => 3600] as $width => $height) {
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0;background:#888"><style>html{overflow:hidden}</style><iframe id="f" src="/" width="' . $width . '" height="' . $height . '" style="border:0;display:block"></iframe><script>'
            . 'const q=s=>document.getElementById("f").contentDocument.querySelector(s);document.getElementById("f").onload=()=>setTimeout(()=>{const a=q("[data-pf=cookie-accept]");if(a)a.click();'
            . 'q("head").insertAdjacentHTML("beforeend","<style>*{transition:none!important;animation:none!important}.pf_rise{opacity:1!important;transform:none!important}</style>");},1500);</script>');
        $file = $out . '/home-' . $width . '.png';
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=9000', '--window-size=' . $width . ',' . $height,
            '--screenshot=' . $file, 'http://127.0.0.1:' . $port . '/__w'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        Tmp::track($p); stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); Tmp::kill($p);
        $t->test("screenshot home-$width", function () use ($t, $file): void { $t->ok(is_file($file) && filesize($file) > 5000, basename($file)); });
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
