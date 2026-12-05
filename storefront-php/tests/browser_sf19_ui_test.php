<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf19_ui_test
// SF19 3-6 on /new-arrivals at 390 and 1440: no empty line under a 1-line title, prices aligned per row; card heart/eye on touch widths
// (26px circle, 14px icon, 44px tap); the quick view X (40px white circle, maroon, border) and dim backdrop (rgba 0,0,0,.45) that closes on click;
// the checkout "Deliver to this address" button (markup + style).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_sf19_ui_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_sf19_ui_test');
$tmp = Tmp::dir('pf_sf19ui_');
$router = BrowserRig::router($tmp);
$measure = static function (string $page, int $width, string $probe) use ($chrome, $tmp): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>const PAGE=' . json_encode($page)
        . ';const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $probe . '}catch(e){done({error:String(e)})}},1500);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8291/__w', $width + 20, 920, 20000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};
$probe = <<<'JS'
const cards = [...d.querySelectorAll('.JEjkwq_card')].filter(c => c.checkVisibility());
const rows = {};
cards.forEach(c => { (rows[c.offsetTop] = rows[c.offsetTop] || []).push(c); });
let misaligned = 0, maxGap1 = 0, rowsOne = 0;
Object.values(rows).forEach(r => {
  const tops = r.map(c => Math.round(c.querySelector('.JEjkwq_priceRow').getBoundingClientRect().top));
  if (Math.max(...tops) - Math.min(...tops) > 1) misaligned++;
  const lh = parseFloat(w.getComputedStyle(r[0].querySelector('h3 a')).lineHeight);
  if (r.every(c => c.querySelector('h3 a').getBoundingClientRect().height < lh * 1.5)) {
    rowsOne++;
    r.forEach(c => { maxGap1 = Math.max(maxGap1, c.querySelector('.JEjkwq_priceRow').getBoundingClientRect().top - c.querySelector('h3 a').getBoundingClientRect().bottom); });
  }
});
const btn = d.querySelector('.JEjkwq_actionBtn'), before = w.getComputedStyle(btn, '::before');
const icon = { tap: Math.round(btn.getBoundingClientRect().width), circle: before.width, svg: Math.round(btn.querySelector('svg').getBoundingClientRect().width) };
d.querySelector('[data-pf="quick-view"]').click();
setTimeout(() => {
  const x = d.querySelector('.pf_qv_close'), cs = w.getComputedStyle(x), scrim = d.querySelector('.pf_qv_scrim');
  const qv = { w: Math.round(x.getBoundingClientRect().width), radius: cs.borderRadius, bg: cs.backgroundColor, color: cs.color, border: cs.borderTopWidth, shadow: cs.boxShadow !== 'none', tap: w.getComputedStyle(x, '::after').width, scrim: w.getComputedStyle(scrim).backgroundColor };
  const mm = w.matchMedia.bind(w); w.matchMedia = q => /reduced-motion/.test(q) ? { matches: true } : mm(q); // headless does not tick this iframe's animations: reduced motion closes at once (the motion path is SF15's)
  scrim.dispatchEvent(new w.MouseEvent('mousedown', { bubbles: true }));
  const t0 = !!d.querySelector('.pf_qv_scrim');
  setTimeout(() => { qv.closed = !d.querySelector('.pf_qv_scrim') || d.querySelector('.pf_qv_scrim').hidden; qv.t0 = t0; qv.op = d.querySelector('.pf_qv_scrim') ? w.getComputedStyle(d.querySelector('.pf_qv_scrim')).opacity : 'gone'; done({ rows: Object.keys(rows).length, misaligned, rowsOne, maxGap1, icon, qv }); }, 1500);
}, 700);
JS;

$server = BrowserRig::serve($router, 8291, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach ([390, 1440] as $width) {
        $t->test("/new-arrivals @{$width}: titles, card icons, quick view X + backdrop", function () use ($t, $measure, $probe, $width): void {
            $r = $measure('/new-arrivals', $width, $probe);
            $t->ok(!isset($r['error']), (string) ($r['error'] ?? ''));
            echo "  info   @{$width}: " . json_encode($r) . "\n";
            $t->ok($r['rows'] > 0, 'cards drawn');
            $t->same(0, $r['misaligned'], 'prices line up in every row');
            $t->ok($r['maxGap1'] <= 8, 'no empty line under 1-line titles (gap ' . $r['maxGap1'] . 'px, rows ' . $r['rowsOne'] . ')');
            $t->same(44, $r['icon']['tap'], 'heart/eye tap area 44px');
            if ($width <= 768) {
                $t->same(['26px', 14], [$r['icon']['circle'], $r['icon']['svg']], 'touch: 26px circle, 14px icon');
            }
            $t->same([40, '50%', 'rgb(255, 255, 255)', 'rgb(128, 0, 32)', '1px', true, '44px'], [$r['qv']['w'], $r['qv']['radius'], $r['qv']['bg'], $r['qv']['color'], $r['qv']['border'], $r['qv']['shadow'], $r['qv']['tap']], 'close X');
            $t->same('rgba(0, 0, 0, 0.45)', $r['qv']['scrim'], 'dim backdrop');
            $t->ok($r['qv']['closed'], 'backdrop click closes ' . json_encode($r['qv']));
        });
    }
} finally {
    BrowserRig::stop($server);
}
$t->test('checkout: "Deliver to this address" full-width primary, then "Delivering here" + tick', function () use ($t): void {
    $root = dirname(__DIR__);
    $view = (string) file_get_contents($root . '/app/Views/shop/checkout.php');
    $css = (string) file_get_contents($root . '/public/assets/site.css');
    $t->contains('<button type="button" class="pf_deliverBtn" data-pf-use-address>Deliver to this address</button>', $view);
    $t->contains('data-pf-deliver-ok hidden>Delivering here <?= Icons::svg(\'circle-check\'', $view);
    $t->ok(!str_contains($view, 'Use this address'), 'old label gone');
    $t->contains('.pf_deliverBtns .pf_deliverBtn { appearance: none; flex: 1 0 100%; min-height: 44px;', $css);
    $t->contains('background: var(--burgundy, #800020); color: #fff;', $css);
});
exit($t->finish());
