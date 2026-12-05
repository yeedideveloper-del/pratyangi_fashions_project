<?php
declare(strict_types=1);

// v54h2: the Notify form sends the colour the shopper is looking at. Mock ERP: MOCK-SAR-001 Maroon (101, in stock) + Gold (102, sold out).
// Opens Maroon, taps Gold, opens the panel and records what the page would POST; subtitle + Highlights follow the chip (and back).
// Run: tools\run_db.ps1 -Only browser_v54h2_notify_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$t = new TestCase('browser_v54h2_notify_test');
$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
DbGuard::connect();
$tmp = Tmp::dir('pf_v54h2_');
BrowserRig::router($tmp);
$port = 8491;
$server = BrowserRig::serve($tmp . '/router.php', $port, []);
$js = 'document.cookie="pf_consent=v1.a0.m0;path=/";const f=document.getElementById("f");f.onload=()=>{const W=f.contentWindow,D=f.contentDocument,sent=[];'
    . 'W.fetch=(u,o)=>{sent.push(JSON.parse(o.body));return Promise.resolve(new Response("{\"ok\":true}",{status:201}));};'
    . 'const txt=s=>{const e=D.querySelector(s);return e?e.textContent.trim():"";};'
    . 'const hl=()=>[...D.querySelectorAll(".pf_highlights li")].map(x=>x.textContent.trim()).filter(x=>/^Colour/.test(x)).join("|");'
    . 'const before={sub:txt(".udK_nG_subtitle"),hl:hl()};'
    . 'D.querySelector("[data-colour-id=\"102\"].pf_colourChip").click();'
    . 'setTimeout(()=>{D.querySelector("[data-pf=notify-open]").click();const n=D.querySelector("[data-pf=notify]");n.contact.value="fan@example.com";n.requestSubmit();'
    . 'setTimeout(()=>{const gold={sub:txt(".udK_nG_subtitle"),hl:hl()};D.querySelector("[data-colour-id=\"101\"].pf_colourChip").click();'
    . 'setTimeout(()=>{document.title=JSON.stringify({sent,before,gold,back:{sub:txt(".udK_nG_subtitle"),hl:hl()}});},300);},600);},300);};f.src="/product?sku=MOCK-SAR-001&colour=101";';
file_put_contents($tmp . '/wrap.html', '<!doctype html><title>x</title><body style="margin:0"><iframe id="f" style="width:1280px;height:900px;border:0"></iframe><script>' . $js . '</script>');
try {
    $dom = BrowserRig::dump($chrome, '', 'http://127.0.0.1:' . $port . '/__w', 1300, 900, 8000);
    $r = preg_match('#<title>(\{.*?\})</title>#', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? json_decode($m[1], true) : null;
    $t->test('the Notify form sends the tapped sold-out colour', function () use ($t, $r): void {
        $t->ok(is_array($r), 'page reported');
        $t->same([['email' => 'fan@example.com', 'sku' => 'MOCK-SAR-001', 'colourId' => 102]], $r['sent'] ?? null);
    });
    $t->test('subtitle + Highlights follow the chosen colour', function () use ($t, $r): void {
        $t->same(['Silk | Maroon', 'Colour: Maroon'], [$r['before']['sub'] ?? null, $r['before']['hl'] ?? null], 'Maroon at first');
        $t->same(['Silk | Gold', 'Colour: Gold'], [$r['gold']['sub'] ?? null, $r['gold']['hl'] ?? null], 'Gold after the tap');
        $t->same(['Silk | Maroon', 'Colour: Maroon'], [$r['back']['sub'] ?? null, $r['back']['hl'] ?? null], 'back to Maroon');
    });
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
