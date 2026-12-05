<?php
declare(strict_types=1);

// v54h design review: sold-out product page states at 320, 390, 768, 1440 px into dist\v54h_screens\ (mock ERP, no network).
// States: in-stock colour (Maroon), sold-out colour (Gold), whole design sold out (MOCK-KUR-002), notify panel success + error.
// Success/error use a stubbed fetch inside the page (the endpoint itself is covered by sf4_payments_test). The page also reports
// layout checks (no sideways scroll, buy area swapped, 44 px targets) which are asserted here.
// Run: tools\run_db.ps1 -Only browser_v54h_shots_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$t = new TestCase('browser_v54h_shots_test');
$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
DbGuard::connect();
$shots = dirname(__DIR__) . '/dist/v54h_screens';
if (!is_dir($shots)) mkdir($shots, 0777, true);
$tmp = Tmp::dir('pf_v54h_');
BrowserRig::router($tmp);
$port = 8481;
$server = BrowserRig::serve($tmp . '/router.php', $port, []);
$states = [
    'instock' => ['/product?sku=MOCK-SAR-001&colour=101', ''],
    'soldcolour' => ['/product?sku=MOCK-SAR-001&colour=102', ''],
    'allsold' => ['/product?sku=MOCK-KUR-002', ''],
    'success' => ['/product?sku=MOCK-SAR-001&colour=102', '201'],
    'error' => ['/product?sku=MOCK-SAR-001&colour=102', '422'],
];
try {
    foreach ([320, 390, 768, 1440] as $w) {
        $h = $w < 768 ? 860 : 900;
        foreach ($states as $name => [$url, $answer]) {
            // the page runs inside an iframe of the same origin: cookie bar accepted, optional stubbed notify answer, then the panel is opened + sent
            $js = 'document.cookie="pf_consent=v1.a0.m0;path=/";const f=document.getElementById("f");f.onload=()=>{const W=f.contentWindow,D=f.contentDocument;'
                . ($answer === '' ? '' : 'W.fetch=()=>Promise.resolve(new Response(' . ($answer === '201' ? '"{\"ok\":true}"' : '"{\"message\":\"Enter a valid email or 10-digit mobile number.\"}"') . ',{status:' . $answer . '}));'
                . 'const c=D.querySelector("[data-pf=notify-open]");c.click();const n=D.querySelector("[data-pf=notify]");n.contact.value=' . ($answer === '201' ? '"asha@example.com"' : '"12345"') . ';n.requestSubmit();')
                . 'setTimeout(()=>{const a=D.querySelector("[data-pf=product]"),vis=s=>{const e=D.querySelector(s);return !!e&&e.getClientRects().length>0;};'
                . 'document.title=JSON.stringify({scroll:D.documentElement.scrollWidth<=W.innerWidth+1,sold:a.classList.contains("pf_soldSel"),add:vis("[data-pf=add-product]"),cta:vis("[data-pf=notify-open]"),qty:vis(".pf_qty"),pin:vis("[data-pf=pincode]"),'
                . 'ctaH:(D.querySelector("[data-pf=notify-open]")||{offsetHeight:0}).offsetHeight,ok:(D.querySelector(".pf_notifyOk")||{}).textContent||"",errBg:getComputedStyle(D.querySelector(".pf_notifyErr")).backgroundColor,err:(D.querySelector(".pf_notifyErr")||{hidden:true}).hidden?"":D.querySelector(".pf_notifyErr").textContent});},1500);};f.src=' . json_encode($url) . ';';
            file_put_contents($tmp . '/wrap.html', '<!doctype html><title>x</title><body style="margin:0"><iframe id="f" style="width:' . $w . 'px;height:' . $h . 'px;border:0;display:block"></iframe><script>' . $js . '</script>');
            $png = $shots . '/' . $name . '_' . $w . '.png';
            @unlink($png);
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--virtual-time-budget=9000', '--window-size=' . $w . ',' . $h, '--user-data-dir=' . Tmp::profile(),
                '--screenshot=' . $png, 'http://127.0.0.1:' . $port . '/__w'], [['null'], ['null'], ['null']], $pipes);
            Tmp::track($p); proc_close($p);
            $dom = BrowserRig::dump($chrome, '', 'http://127.0.0.1:' . $port . '/__w', $w, $h, 9000);
            $r = preg_match('#<title>(\{.*?\})</title>#', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? json_decode($m[1], true) : null;
            $t->test("$name at $w px", function () use ($t, $r, $name, $png, $w): void {
                $t->ok(is_file($png), 'screenshot written');
                $t->ok(is_array($r), 'page reported its layout');
                if (!is_array($r)) return;
                $t->ok($r['scroll'], 'no sideways scroll');
                if ($name === 'instock') { $t->same([false, true, false], [$r['sold'], $r['add'], $r['cta']], 'Add to bag shown, no Notify'); return; }
                $t->same([true, false, true, false, false], [$r['sold'], $r['add'], $r['cta'], $r['qty'], $r['pin']], 'Notify in place of Add to bag; no qty, no delivery line');
                $t->ok($r['ctaH'] >= 44, 'Notify button at least 44 px tall');
                if ($name === 'success') $t->same("\u{2713} We'll tell you when Gold is back.", $r['ok']);
                if ($name === 'error') $t->same(['', 'Enter a valid email or 10-digit mobile number.', 'rgba(0, 0, 0, 0)'], [$r['ok'], $r['err'], $r['errBg']], 'v54h2: red text, no background block');
            });
        }
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
