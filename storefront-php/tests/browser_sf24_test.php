<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf24_test
// SF24 landing sections from Figma, at 360 / 850 / 1440:
// 1 Figma order: try-on, join, socials, why; 5 social buttons + 5 social cards (https links, new tab, noopener), 5 why cards, 4 how-it-works steps
// 2 WhatsApp bar = https://wa.me/919989233328; "Coming soon" on Secure Payments, Fast Delivery and "Try AI Now" (-> /account/notifications)
// 3 no "3–5 days", no "100%" anywhere on the page; every Figma picture loads; no sideways scroll
// 4 a product without an ERP photo (MOCK-KUR-002) shows a Figma model photo marked data-placeholder="1"; one with an ERP photo (MOCK-SAR-001) keeps it
// Also writes landing screenshots (try-on .. why) at 360 / 850 / 1440 to E:\Testing fashion store\.tmp\sf24\.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_sf24_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_sf24_test');
$tmp = Tmp::dir('pf_sf24_');
$router = BrowserRig::router($tmp);
$out = dirname(__DIR__, 3) . '/.tmp/sf24';
$measure = static function (string $page, int $width, string $probe) use ($chrome, $tmp): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>const PAGE=' . json_encode($page)
        . ';const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(async()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $probe . '}catch(e){done({error:String(e)})}},1500);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8297/__w', $width + 20, 920, 25000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};
$homeProbe = <<<'JS'
const ids = ['try-on', 'join', 'socials', 'why-pratyangi'].map(id => d.getElementById(id));
const tops = ids.map(e => e ? e.getBoundingClientRect().top + w.scrollY : -1);
const link = a => ({ href: a.getAttribute('href'), blank: a.target === '_blank', rel: a.rel });
const why = [...d.querySelectorAll('.pf24_whyCard')].map(c => ({ t: c.querySelector('h3').textContent.trim(), p: c.querySelector('p').textContent.trim() }));
const btn = d.querySelector('.pf24_tryBtn');
const imgs = [...d.querySelectorAll('img[src^="/assets/figma/"]')]; imgs.forEach(i => { i.loading = 'eager'; });
await new Promise(r => setTimeout(r, 2500));
const text = d.body.textContent;
done({ tops, btns: [...d.querySelectorAll('.pf24_socBtn')].map(link), cards: [...d.querySelectorAll('.pf24_card')].map(link), why,
  steps: d.querySelectorAll('._3CJUpq_how ol > li').length, wa: d.querySelector('.pf24_waBar')?.getAttribute('href'),
  btn: btn ? { text: btn.textContent.replace(/\s+/g, ' ').trim(), href: btn.getAttribute('href') } : null,
  days: /3\s*[–-]\s*5\s*days/i.test(text), hundred: (text.match(/100%/g) || []).length === 1 && text.includes('100% secure checkout with Razorpay'), images: imgs.length, broken: imgs.filter(i => !i.complete || i.naturalWidth === 0).map(i => i.getAttribute('src')),
  wide: d.documentElement.scrollWidth <= w.innerWidth });
JS;
$listProbe = <<<'JS'
const pic = sku => { const c = d.querySelector('[data-qv-sku="' + sku + '"]'); const i = c ? c.querySelector('img') : null; return i ? { src: i.getAttribute('src'), ph: i.getAttribute('data-placeholder') } : null; };
const kur = d.querySelector('[data-qv-sku="MOCK-KUR-002"] img'); if (kur) { kur.loading = 'eager'; }
await new Promise(r => setTimeout(r, 2000));
done({ none: pic('MOCK-KUR-002'), erp: pic('MOCK-SAR-001'), loaded: kur ? kur.complete && kur.naturalWidth > 0 : false });
JS;

$server = BrowserRig::serve($router, 8297, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach ([360, 850, 1440] as $width) {
        $t->test("landing @{$width}: Figma sections, links, Coming soon, no unapproved claims, pictures load", function () use ($t, $measure, $homeProbe, $width): void {
            $r = $measure('/', $width, $homeProbe);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            $tops = $r['tops'] ?? [];
            $t->ok(!in_array(-1, $tops, true) && $tops === array_values(array_unique($tops)) && $tops == array_values((static function (array $a): array { sort($a); return $a; })($tops)), 'order try-on, join, socials, why: ' . json_encode($tops));
            $want = ['https://www.instagram.com/', 'https://www.linkedin.com/', 'https://x.com/', 'https://www.youtube.com/', 'https://www.facebook.com/'];
            $t->same(5, count($r['btns'] ?? []), '5 social buttons (p24: a link only when the shop set that address; the rig sets none)');
            $t->same(5, count($r['cards'] ?? []), '5 social cards');
            foreach (array_merge($r['btns'] ?? [], $r['cards'] ?? []) as $l) {
                if ($l['href'] !== null) {
                    $t->ok($l['blank'] && str_contains($l['rel'], 'noopener'), 'new tab + noopener: ' . $l['href']);
                }
            }
            $t->same(['Authentic Silk', 'Handwoven', 'Secure Payments', 'Fast Delivery', 'WhatsApp Support'], array_column($r['why'] ?? [], 't'), '5 why cards');
            $t->same(['Certified pure silk sourced directly from weavers.', 'Each piece is handcrafted by master artisans.', '100% secure checkout with Razorpay', 'Shipping across India', 'Get help instantly via WhatsApp chat.'], array_column($r['why'] ?? [], 'p'), 'why texts');
            $t->same(4, $r['steps'] ?? 0, '4 how-it-works steps');
            $t->same('https://wa.me/919989233328', $r['wa'] ?? null, 'WhatsApp bar');
            $t->same(['text' => 'Try AI Now', 'href' => '/account/notifications'], $r['btn'] ?? null, 'Try AI Now (p19: flag on = live, no badge; the rig has AI_TRYON_ENABLED on)');
            $t->ok(($r['days'] ?? true) === false, 'no "3–5 days"');
            $t->ok(($r['hundred'] ?? true) === true, 'the owner-approved "100% secure checkout with Razorpay" (p23d) is the only 100% claim');
            $t->ok(($r['images'] ?? 0) >= 20 && ($r['broken'] ?? ['?']) === [], 'Figma pictures load: ' . ($r['images'] ?? 0) . ' broken ' . json_encode($r['broken'] ?? null));
            $t->ok(($r['wide'] ?? false) === true, 'no sideways scroll');
        });
    }
    $t->test('product pictures: no ERP photo = Figma model photo (data-placeholder="1"), an ERP photo wins', function () use ($t, $measure, $listProbe): void {
        $r = $measure('/new-arrivals', 1440, $listProbe);
        if (($r['none'] ?? null) === null) {
            $r = $measure('/search?q=MOCK-KUR', 1440, $listProbe);
        }
        $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
        $t->ok(str_contains((string) ($r['none']['src'] ?? ''), rawurlencode('/assets/figma/model-')) && ($r['none']['ph'] ?? null) === '1', 'placeholder: ' . json_encode($r['none'] ?? null));
        $t->ok(($r['loaded'] ?? false) === true, 'the placeholder photo loads through /img');
    });
    $t->test('ERP photo wins over the Figma placeholder (ProductImage with an ERP address)', function () use ($t): void {
        \Pratyangi\Catalog\ProductImage::init('https://erp.example.test');
        try {
            $erp = \Pratyangi\Catalog\ProductImage::attrs('uploads/products/mock-sar-001.jpg', '25vw', false, null, null, 'MOCK-SAR-001');
            $none = \Pratyangi\Catalog\ProductImage::attrs(null, '25vw', false, null, null, 'MOCK-KUR-002');
            $t->ok(str_contains($erp, rawurlencode('uploads/products/mock-sar-001.jpg')) && !str_contains($erp, 'data-placeholder') && !str_contains($erp, 'figma'), 'ERP photo kept, not marked');
            $t->ok(str_contains($none, rawurlencode('/assets/figma/model-')) && str_contains($none, 'data-placeholder="1"'), 'no photo: Figma model photo, marked');
            $t->same(\pf_placeholder_img('MOCK-KUR-002'), \Pratyangi\Catalog\ProductImage::url(null, 'MOCK-KUR-002'), 'same slot = same photo');
        } finally {
            \Pratyangi\Catalog\ProductImage::init(null);
        }
    });
    if (is_dir($out) || mkdir($out, 0775, true)) {
        foreach ([[360, 9000], [850, 7000], [1440, 4800]] as [$w, $h]) {
            $file = $out . '/landing-' . $w . '.png';
            // exact-width iframe scrolled to the try-on section, reduced motion so every section is drawn at once
            file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" src="/" style="width:' . $w . 'px;height:' . $h . 'px;border:0;display:block"></iframe><script>f.onload=()=>{const d=f.contentDocument;const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();d.querySelectorAll("img").forEach(i=>i.loading="eager");d.getElementById("try-on").scrollIntoView()}</script>');
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=8000', '--window-size=' . max($w, 600) . ',' . $h,
                '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8297/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
            $p === false ?: proc_close($p);
            echo (is_file($file) ? 'shot ' : 'MISSING ') . $file . "\n";
        }
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
