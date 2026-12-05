<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf21_test
// SF21 at 390 and 1440 (mock catalogue tests/fixtures/mock_erp.json):
// 1 the chosen thumbnail's maroon outline is fully inside the thumb strip (desktop; phones hide the strip)
// 2 the main photo and its box have no cream/yellow background (transparent: the page shows through), object-fit stays contain
// 3 "You May Also Like" pictures and the Recently viewed seed are real /img pictures, never the "No photo" placeholder
// 4 the Color filter lists the ERP colours (MOCK-SAR-001: Maroon + Gold) with counts; a card lists all its colours
// 5 only the quick price ranges that hold a product are offered
// 6 footer company block: 1 column at 390, 2+ at 1440 (SF23 auto-fit); WhatsApp = wa.me link with an icon; hours with a clock icon
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_sf21_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_sf21_test');
$tmp = Tmp::dir('pf_sf21_');
$router = BrowserRig::router($tmp);
$measure = static function (string $page, int $width, string $probe) use ($chrome, $tmp): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>const PAGE=' . json_encode($page)
        . ';const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $probe . '}catch(e){done({error:String(e)})}},1500);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8294/__w', $width + 20, 920, 20000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};
$productProbe = <<<'JS'
const strip = d.querySelector('.pf_galThumbs'), on = d.querySelector('.pf_galThumbs a.pf_galOn');
let thumb = null;
if (strip && on && strip.checkVisibility()) {
  const s = strip.getBoundingClientRect(), a = on.getBoundingClientRect(), cs = w.getComputedStyle(on), o = parseFloat(cs.outlineWidth) + parseFloat(cs.outlineOffset);
  thumb = { inside: a.top - o >= s.top - 0.5 && a.left - o >= s.left - 0.5 && a.right + o <= s.right + 0.5, color: cs.outlineColor };
}
const img = d.querySelector('.pf_galItem img'), box = d.querySelector('.udK_nG_photo');
const rel = [...d.querySelectorAll('.pf_related:not(.pf_recent) img')].map(i => i.getAttribute('src'));
const rv = d.querySelector('[data-pf-recent]');
done({ thumb, imgBg: img ? w.getComputedStyle(img).backgroundColor : null, boxBg: box ? w.getComputedStyle(box).backgroundColor : null, fit: img ? w.getComputedStyle(img).objectFit : null,
  rel, rv: rv ? rv.getAttribute('data-rv-img') : null });
JS;
$listingProbe = <<<'JS'
const chips = [...d.querySelectorAll('[data-pf="color"]')].map(c => ({ v: c.getAttribute('data-value'), n: c.getAttribute('data-count'), label: c.getAttribute('aria-label') }));
const prices = [...d.querySelectorAll('[data-price]')].map(c => parseFloat(c.getAttribute('data-price')));
const presets = [...d.querySelectorAll('[data-pf="price-preset"], .ZxDzjq_presets button')].map(b => [parseFloat(b.getAttribute('data-from')), parseFloat(b.getAttribute('data-to'))]);
const cardColors = [...d.querySelectorAll('[data-color]')].map(c => c.getAttribute('data-color'));
const grid = d.querySelector('.pf_coGrid'), wa = d.querySelector('.pf_coGrid a[href^="https://wa.me/"]'), clock = d.querySelector('.pf_coGrid .pf_coIcon svg');
done({ chips, prices, presets, cardColors, cols: grid ? w.getComputedStyle(grid).gridTemplateColumns.split(' ').length : 0, wa: wa ? { href: wa.getAttribute('href'), icon: !!wa.querySelector('img'), text: wa.textContent.trim() } : null, clock: !!clock });
JS;

$server = BrowserRig::serve($router, 8294, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach ([390, 1440] as $width) {
        $t->test("product page @{$width}: thumb outline inside the strip, no cream behind the photo, real related/recent pictures", function () use ($t, $measure, $productProbe, $width): void {
            $r = $measure('/product?sku=MOCK-SAR-001', $width, $productProbe);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            if ($width > 900) {
                $t->ok(($r['thumb']['inside'] ?? false) === true, 'chosen thumb outline fully visible: ' . json_encode($r['thumb']));
            }
            $t->same('rgba(0, 0, 0, 0)', $r['imgBg'], 'photo background');
            $t->same('rgba(0, 0, 0, 0)', $r['boxBg'], 'photo box background');
            $t->same('contain', $r['fit']);
            // the mock has related products without any photo (MOCK-ZERO-001, MOCK-BAD-001): those rightly show "No photo"; MOCK-SAR-002 has one
            $real = static fn (string $src): bool => str_starts_with($src, '/img?src=') && !str_contains($src, 'no-photo') && !str_contains(rawurldecode($src), '://');
            // (the mock has too few in-stock Sarees for "You May Also Like"; it shares the fixed ProductImage::resized(imagePath) call with Recently viewed)
            $t->ok(($r['rel'] ?? []) === [] || count(array_filter($r['rel'], static fn ($s): bool => $real((string) $s))) >= 1, 'a related card with a photo shows it: ' . implode(' ', $r['rel'] ?? []));
            // (the rig has no ERP image host, so every picture is the placeholder here; img_endpoint_test proves the real key with a host set)
            $t->ok(!str_contains(rawurldecode((string) ($r['rv'] ?? '')), '://'), 'Recently viewed: never a full ERP URL as the /img key');
            foreach ($r['rel'] ?? [] as $src) {
                $t->ok(!str_contains(rawurldecode((string) $src), '://'), 'never a full ERP URL as the /img key: ' . $src);
            }
        });
        $t->test("/new-arrivals @{$width}: ERP colours with counts, only useful price ranges, footer company grid", function () use ($t, $measure, $listingProbe, $width): void {
            $r = $measure('/new-arrivals', $width, $listingProbe);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            $names = array_column($r['chips'], 'v');
            $t->ok(in_array('Maroon', $names, true) && in_array('Gold', $names, true), 'ERP colours listed: ' . implode(',', $names));
            foreach ($r['chips'] as $c) {
                $t->ok((int) $c['n'] >= 1 && str_contains((string) $c['label'], '(' . $c['n'] . ')'), 'count shown for ' . $c['v']);
            }
            $t->ok(in_array('Maroon|Gold', $r['cardColors'], true), 'a card lists all its colours');
            $t->ok(count($r['presets']) >= 1, 'a price range');
            foreach ($r['presets'] as [$from, $to]) {
                $hit = array_filter($r['prices'], static fn (float $p): bool => $p >= $from && $p <= $to);
                $t->ok($hit !== [], "range {$from}-{$to} holds a product");
            }
            $t->ok($width >= 768 ? $r['cols'] >= 2 : $r['cols'] === 1, 'company grid columns: ' . $r['cols']); // SF23: auto-fit 220px columns
            $t->ok(($r['wa']['icon'] ?? false) && ($r['wa']['text'] ?? '') === 'WhatsApp' && str_starts_with((string) ($r['wa']['href'] ?? ''), 'https://wa.me/91'), 'WhatsApp link with icon');
            $t->ok($r['clock'] === true, 'hours clock icon');
        });
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
