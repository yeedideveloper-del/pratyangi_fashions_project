<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf28_test
// SF28 at 390: tap (touchstart/touchend + click) on the logo, a product card, Add to bag, the tab bar and a footer link:
// - computed -webkit-tap-highlight-color is transparent (one global rule on html; no per-element copies)
// - pointer focus (focus({focusVisible:false}), what Chrome does after a tap/click) draws no outline
// - keyboard focus (focus({focusVisible:true}), what Tab does) draws the 2px maroon outline with a 2px offset
// - the logo and product pictures: draggable="false", user-select none, -webkit-user-drag none; the logo: no touch callout, no press-tint box
// - no link falls back to the browser blue/purple
// Note: the rig has no real touch/keyboard input (Chrome --dump-dom); focusVisible is the platform's own switch for the two kinds of focus.
// Screenshot after tapping the logo: E:\Testing fashion store\.tmp\sf28\logo-tap-390.png
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_sf28_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_sf28_test');
$tmp = Tmp::dir('pf_sf28_');
$router = BrowserRig::router($tmp);
$out = dirname(__DIR__, 3) . '/.tmp/sf28';
$measure = static function (string $page, string $probe) use ($chrome, $tmp): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:390px;height:844px;border:0"></iframe><script>const PAGE=' . json_encode($page)
        . ';const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(async()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $probe . '}catch(e){done({error:String(e)})}},1500);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8299/__w', 410, 864, 20000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};
// each target: tap (touch events + click, navigation blocked), then pointer focus, then keyboard focus
$probe = <<<'JS'
const check = (name, el) => {
  if (!el) return { name, missing: true };
  el.addEventListener('click', e => e.preventDefault(), { once: true });
  const pt = { identifier: 1, target: el, clientX: 5, clientY: 5 };
  el.dispatchEvent(new TouchEvent('touchstart', { bubbles: true, cancelable: true, touches: [new Touch(pt)], changedTouches: [new Touch(pt)] }));
  el.dispatchEvent(new TouchEvent('touchend', { bubbles: true, cancelable: true, touches: [], changedTouches: [new Touch(pt)] }));
  el.click();
  const tap = w.getComputedStyle(el).webkitTapHighlightColor;
  el.blur(); el.focus({ focusVisible: false }); const ptr = { fv: el.matches(':focus-visible'), style: w.getComputedStyle(el).outlineStyle, width: w.getComputedStyle(el).outlineWidth };
  el.blur(); el.focus({ focusVisible: true }); const kb = { fv: el.matches(':focus-visible'), style: w.getComputedStyle(el).outlineStyle, width: w.getComputedStyle(el).outlineWidth, color: w.getComputedStyle(el).outlineColor, offset: w.getComputedStyle(el).outlineOffset };
  el.blur();
  return { name, tag: el.tagName, tap, ptr, kb };
};
const targets = [['logo', d.querySelector('a.pSCCwa_brand')], ['product card', d.querySelector('.JEjkwq_card a')], ['tab bar', d.querySelector('.pf_tray a, .pf_tray button')], ['footer link', d.querySelector('.f_viWW_footerColumn a')], ['add to bag', d.querySelector('.udK_nG_add, [data-pf="add-product"], .JEjkwq_addToCart')]];
const res = targets.map(([n, e]) => check(n, e));
const logoImg = d.querySelector('.pf_lockup img, .pSCCwa_brandLogo img'), logoLink = d.querySelector('a.pSCCwa_brand');
const pics = [...d.querySelectorAll('.JEjkwq_photo img, .pf_galItem img')].slice(0, 6).map(i => ({ drag: i.getAttribute('draggable'), sel: w.getComputedStyle(i).userSelect, udrag: w.getComputedStyle(i).webkitUserDrag }));
const sheetsHave = sel => [...d.styleSheets].some(s => { try { return [...s.cssRules].some(r => (r.selectorText || '').includes(sel) && /tap-highlight/.test(r.cssText)); } catch (e) { return false; } });
const blue = [...d.querySelectorAll('a')].filter(a => a.checkVisibility()).map(a => w.getComputedStyle(a).color).filter(c => /^rgb\(0, 0, 238\)|^rgb\(85, 26, 139\)|^rgb\(0, 0, 255\)/.test(c));
done({ res, html: w.getComputedStyle(d.documentElement).webkitTapHighlightColor, copies: sheetsHave('.pf_trayTab') || sheetsHave('.pf_lbar button'),
  logo: logoImg ? { drag: logoImg.getAttribute('draggable'), sel: w.getComputedStyle(logoImg).userSelect, udrag: w.getComputedStyle(logoImg).webkitUserDrag, callout: w.getComputedStyle(logoImg).webkitTouchCallout, bg: w.getComputedStyle(logoLink).backgroundColor } : null,
  pics, blue: blue.length });
JS;

$server = BrowserRig::serve($router, 8299, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach (['home' => '/', 'product page' => '/product?sku=MOCK-SAR-001'] as $label => $page) {
        $t->test("taps @390 on the {$label}: no tap highlight, no ring after a tap, a maroon ring after Tab", function () use ($t, $measure, $probe, $page, $label): void {
            $r = $measure($page, $probe);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            $t->same('rgba(0, 0, 0, 0)', $r['html'] ?? null, 'html: tap highlight transparent');
            $t->ok(($r['copies'] ?? true) === false, 'no per-element tap-highlight copies left');
            $want = $label === 'home' ? ['logo', 'product card', 'tab bar', 'footer link'] : ['logo', 'tab bar', 'footer link', 'add to bag'];
            foreach ($r['res'] ?? [] as $x) {
                if (!in_array($x['name'], $want, true)) {
                    continue;
                }
                $t->ok(empty($x['missing']), $x['name'] . ' found');
                if (!empty($x['missing'])) {
                    continue;
                }
                $t->same('rgba(0, 0, 0, 0)', $x['tap'], $x['name'] . ': tap highlight transparent');
                $t->ok($x['ptr']['fv'] === false && ($x['ptr']['style'] === 'none' || $x['ptr']['width'] === '0px'), $x['name'] . ': no ring after a tap/click ' . json_encode($x['ptr']));
                $t->ok($x['kb']['fv'] === true && $x['kb']['style'] === 'solid' && $x['kb']['width'] === '2px' && $x['kb']['offset'] === '2px' && $x['kb']['color'] === 'rgb(128, 0, 32)', $x['name'] . ': maroon 2px ring after Tab ' . json_encode($x['kb']));
            }
            $l = $r['logo'] ?? [];
            $t->ok(($l['drag'] ?? null) === 'false' && ($l['sel'] ?? null) === 'none' && ($l['udrag'] ?? null) === 'none', 'logo: not draggable/selectable ' . json_encode($l));
            $t->same('rgba(0, 0, 0, 0)', $l['bg'] ?? null, 'logo link: no background box');
            // -webkit-touch-callout is iOS-only: desktop Chrome neither computes nor keeps it, so the rule is checked in the shipped CSS
            $t->ok(preg_match('/\.pf_lockup img, \.pSCCwa_brandLogo img, \.pSCCwa_brand \{ -webkit-touch-callout: none; \}/', (string) file_get_contents(dirname(__DIR__) . '/public/assets/site.css')) === 1, 'logo: no long-press callout (site.css)');
            $t->ok(!str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/site.css'), ':active:not(:disabled) {'), 'the press tint skips the logo and pictures');
            $t->ok(count($r['pics'] ?? []) >= 1, 'product pictures found');
            foreach ($r['pics'] ?? [] as $p) {
                $t->ok($p['drag'] === 'false' && $p['sel'] === 'none' && $p['udrag'] === 'none', 'product picture: not draggable/selectable ' . json_encode($p));
            }
            $t->same(0, $r['blue'] ?? -1, 'no link in the browser default blue/purple');
        });
    }
    if (is_dir($out) || mkdir($out, 0775, true)) {
        $file = $out . '/logo-tap-390.png';
        // the logo after a tap: touch events + click (navigation blocked) + pointer focus, as on a phone
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" src="/" style="width:390px;height:844px;border:0;display:block"></iframe><script>f.onload=()=>{const d=f.contentDocument,w=f.contentWindow;const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();const l=d.querySelector("a.pSCCwa_brand");l.addEventListener("click",e=>e.preventDefault());const p={identifier:1,target:l,clientX:5,clientY:5};l.dispatchEvent(new TouchEvent("touchstart",{bubbles:true,touches:[new Touch(p)],changedTouches:[new Touch(p)]}));l.dispatchEvent(new TouchEvent("touchend",{bubbles:true,touches:[],changedTouches:[new Touch(p)]}));l.click();l.focus({focusVisible:false})}</script>');
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=5000', '--window-size=600,844',
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8299/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        echo (is_file($file) ? 'shot ' : 'MISSING ') . $file . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
