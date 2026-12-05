<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf25_test
// SF25 at 360 / 850 / 1440:
// 1 product cards (/new-arrivals) + You May Also Like / Recently viewed: frame 4:5, picture contain + top, image top >= frame top, never larger than the frame (no crop)
// 2 product page: the frame has no empty band > 4px around the picture; the arrows sit inside the picture
// 3 the chosen thumbnail's outline (offset -2px) is fully inside the thumb column and the viewport
// 4 every +91 field (signup, login, help, account mobile, address dialog): "+91" centre within 2px of the typed-text centre; the divider spans the full field height
// 5 pincode box without Shiprocket: "Ships across India", never a day count
// Screenshots (cards, product page + thumbs, +91) at 360 and 1440 into E:\Testing fashion store\.tmp\sf25\.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_sf25_test: Chrome not found\n";
    exit(0);
}
$pdo = DbGuard::connect();
$t = new TestCase('browser_sf25_test');
$tmp = Tmp::dir('pf_sf25_');
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'SF25 Check', 'email' => 'sf25' . bin2hex(random_bytes(3)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
$t->same(201, $signup->status(), 'test account (for /account: account mobile + address dialog)');
$router = BrowserRig::router($tmp);
$out = dirname(__DIR__, 3) . '/.tmp/sf25';
$measure = static function (string $page, int $width, string $probe) use ($chrome, $tmp): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>const PAGE=' . json_encode($page)
        . ';const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(async()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $probe . '}catch(e){done({error:String(e)})}},1500);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8298/__w', $width + 20, 920, 25000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};
// picture checks: contain + top, frame ratio, image box inside the frame, the drawn picture never larger than its box
$fit = <<<'JS'
const fit = (img, frame) => { img.loading = 'eager'; const cs = w.getComputedStyle(img), ib = img.getBoundingClientRect(), fb = frame.getBoundingClientRect();
  const s = img.naturalWidth ? Math.min(ib.width / img.naturalWidth, ib.height / img.naturalHeight) : 0;
  return { fit: cs.objectFit, pos: cs.objectPosition, frameRatio: Math.round(fb.width / fb.height * 1000) / 1000, topOk: ib.top >= fb.top - 0.5, inside: ib.left >= fb.left - 0.5 && ib.right <= fb.right + 0.5 && ib.bottom <= fb.bottom + 0.5,
    drawnOk: s > 0 && img.naturalWidth * s <= ib.width + 0.5 && img.naturalHeight * s <= ib.height + 0.5, loaded: img.naturalWidth > 0 }; };
JS;
$cardProbe = $fit . <<<'JS'
d.querySelectorAll('.JEjkwq_photo img').forEach(i => { i.loading = 'eager'; });
await new Promise(r => setTimeout(r, 2500));
done({ cards: [...d.querySelectorAll('.JEjkwq_photo')].map(f => fit(f.querySelector('img'), f)) });
JS;
$pdpProbe = $fit . <<<'JS'
d.querySelectorAll('.pf_related img, .pf_galItem img').forEach(i => { i.loading = 'eager'; });
await new Promise(r => setTimeout(r, 2500));
const frame = [...d.querySelectorAll('.udK_nG_photo')].find(e => e.checkVisibility()), img = frame ? frame.querySelector('.pf_galItem img') : null;
let band = null, arrows = [];
if (frame && img && img.naturalWidth) { const fb = frame.getBoundingClientRect(), s = Math.min(fb.width / img.naturalWidth, fb.height / img.naturalHeight);
  band = Math.round(Math.max(fb.width - img.naturalWidth * s, fb.height - img.naturalHeight * s) * 10) / 10;
  arrows = [...frame.parentElement.querySelectorAll('.pf_galArrow')].filter(a => a.checkVisibility()).map(a => { const r = a.getBoundingClientRect(); return r.left >= fb.left && r.right <= fb.right && r.top >= fb.top && r.bottom <= fb.bottom; }); }
const strip = [...d.querySelectorAll('.pf_galThumbs')].find(e => e.checkVisibility()), on = strip ? strip.querySelector('a.pf_galOn') : null;
let thumb = null;
if (on) { const s = strip.getBoundingClientRect(), a = on.getBoundingClientRect(), cs = w.getComputedStyle(on), o = parseFloat(cs.outlineOffset) + parseFloat(cs.outlineWidth);
  const box = { l: a.left - Math.max(o, 0), r: a.right + Math.max(o, 0), t: a.top - Math.max(o, 0), b: a.bottom + Math.max(o, 0) };
  thumb = { offset: cs.outlineOffset, inStrip: box.l >= s.left && box.r <= s.right && box.t >= s.top && box.b <= s.bottom, inView: box.l >= 0 && box.r <= w.innerWidth, color: cs.outlineColor }; }
const rel = [...d.querySelectorAll('.pf_related img')].map(i => fit(i, i));
const pin = d.querySelector('[data-pf="pincode"]');
let pinText = null;
if (pin) { pin.querySelector('input').value = '500081'; pin.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true })); await new Promise(r => setTimeout(r, 300)); pinText = pin.querySelector('[data-pf="pincode-result"]').textContent; }
done({ band, arrows, thumb, rel, pinText, pins: pin ? pin.getAttribute('data-pins') : null });
JS;
// the +91 probe from SF20 (Range over "+91" vs a probe span with the input's font), now on every .pf_tel, plus the divider height
$telProbe = <<<'JS'
const out = [];
d.querySelectorAll('.pf_tel').forEach(box => {
  const p = box.querySelector('.pf_telPrefix'), inp = box.querySelector('input');
  for (let n = box; n && n !== d.body; n = n.parentElement) { if (n.hidden) n.hidden = false; if (w.getComputedStyle(n).display === 'none') n.style.display = 'block'; }
  const r = d.createRange(); r.selectNodeContents(p); const pr = r.getBoundingClientRect();
  const ib = inp.getBoundingClientRect(), cs = w.getComputedStyle(inp), bb = box.getBoundingClientRect(), bcs = w.getComputedStyle(box);
  const inputTextMid = ib.top + parseFloat(cs.borderTopWidth) + parseFloat(cs.paddingTop) + (ib.height - parseFloat(cs.borderTopWidth) - parseFloat(cs.borderBottomWidth) - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom)) / 2;
  const inner = bb.height - parseFloat(bcs.borderTopWidth) - parseFloat(bcs.borderBottomWidth);
  out.push({ id: inp.id, off: Math.round(((pr.top + pr.height / 2) - inputTextMid) * 10) / 10, divider: Math.round(p.getBoundingClientRect().height), inner: Math.round(inner), border: w.getComputedStyle(p).borderRightWidth });
});
done({ fields: out });
JS;

$server = BrowserRig::serve($router, 8298, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => $cookie, 'PF_CC_ALL' => '0']);
try {
    foreach ([360, 850, 1440] as $width) {
        $t->test("cards @{$width}: 4:5 frame, whole picture (contain, top), never cropped", function () use ($t, $measure, $cardProbe, $width): void {
            $r = $measure('/new-arrivals', $width, $cardProbe);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            $t->ok(count($r['cards'] ?? []) >= 3, 'cards: ' . count($r['cards'] ?? []));
            foreach ($r['cards'] ?? [] as $i => $c) {
                $t->ok($c['fit'] === 'contain' && str_starts_with($c['pos'], '50% 0%') && abs($c['frameRatio'] - 0.8) < 0.01 && $c['topOk'] && $c['inside'] && $c['drawnOk'] && $c['loaded'], "card $i: " . json_encode($c));
            }
        });
        $t->test("product page @{$width}: no band > 4px, arrows inside, thumb outline inside, related pictures whole, pincode coming soon", function () use ($t, $measure, $pdpProbe, $width): void {
            $r = $measure('/product?sku=MOCK-SAR-001', $width, $pdpProbe);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            $t->ok(($r['band'] ?? 99) <= 4, 'empty band around the picture: ' . json_encode($r['band'] ?? null));
            $t->ok(!in_array(false, $r['arrows'] ?? [], true), 'arrows inside the picture: ' . json_encode($r['arrows'] ?? null));
            if ($width >= 900) {
                $t->ok(($r['thumb']['offset'] ?? '') === '-2px' && ($r['thumb']['inStrip'] ?? false) && ($r['thumb']['inView'] ?? false), 'thumb outline fully inside: ' . json_encode($r['thumb'] ?? null));
            }
            foreach ($r['rel'] ?? [] as $i => $c) {
                $t->ok($c['fit'] === 'contain' && str_starts_with($c['pos'], '50% 0%') && $c['drawnOk'], "related/recent $i: " . json_encode($c));
            }
            $t->same(null, $r['pins'] ?? null, 'p12: no delivery-area list on the box');
            $t->same('Ships across India', $r['pinText'] ?? null, 'p12: pincode answer without Shiprocket');
        });
        foreach (['/signup', '/login', '/account-help', '/account'] as $page) {
            $t->test("+91 @{$width} {$page}: centred with the typed text, divider full height", function () use ($t, $measure, $telProbe, $width, $page): void {
                $r = $measure($page, $width, $telProbe);
                $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
                $t->ok(count($r['fields'] ?? []) >= 1, 'phone fields on ' . $page . ': ' . count($r['fields'] ?? []));
                foreach ($r['fields'] ?? [] as $f) {
                    $t->ok(abs($f['off']) <= 2, $f['id'] . ': +91 centre off by ' . $f['off'] . 'px');
                    $t->ok($f['divider'] >= $f['inner'] - 1 && $f['border'] === '1px', $f['id'] . ': divider ' . $f['divider'] . 'px of ' . $f['inner'] . 'px');
                }
            });
        }
    }
    if (is_dir($out) || mkdir($out, 0775, true)) {
        foreach ([360, 1440] as $w) {
            foreach (['cards' => '/new-arrivals', 'product' => '/product?sku=MOCK-SAR-001', 'phone' => '/signup'] as $name => $page) {
                $file = $out . '/' . $name . '-' . $w . '.png';
                file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" src="' . $page . '" style="width:' . $w . 'px;height:1100px;border:0;display:block"></iframe><script>f.onload=()=>{const d=f.contentDocument;const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();d.querySelectorAll("img").forEach(i=>i.loading="eager");const t=d.querySelector(".pf_tel, .JEjkwq_photo, .udK_nG_photo");if(t)t.scrollIntoView({block:"center"})}</script>');
                $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=6000', '--window-size=' . max($w, 600) . ',1100',
                    '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8298/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
                $p === false ?: proc_close($p);
                echo (is_file($file) ? 'shot ' : 'MISSING ') . $file . "\n";
            }
        }
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
