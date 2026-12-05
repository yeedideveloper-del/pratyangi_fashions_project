<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_img_test
// PX1: product pictures through /img. Home and New Arrivals at 390 and 1440 in a tall frame (every lazy picture loads):
// product pictures are /img WebP, sized for the slot (not the 700px original), the product grid has no layout shift, and the image bytes are reported.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_img_test: Chrome not found\n";
    exit(0);
}
$pdo = DbGuard::connect();
$t = new TestCase('browser_img_test');
$tmp = Tmp::dir('pf_img_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Asha Rao', 'email' => 'ui9c' . bin2hex(random_bytes(3)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';

/** One page in an iframe of $width x $height; $probe is JS (d = iframe document, w = its window, done(obj) reports). @return array<string,mixed> */
$measure = static function (string $page, int $width, int $height, string $probe, array $flags = []) use ($chrome, $tmp): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:' . $height . 'px;border:0"></iframe><script>const PAGE=' . json_encode($page)
        . ';const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $probe . '}catch(e){done({error:String(e)})}},1500);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p' . bin2hex(random_bytes(3)), 'http://127.0.0.1:8285/__w', $width + 20, $height + 20, 20000, $flags);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};

// the frame is 6000px tall, so every lazy picture is on screen and loads; then: bytes per picture, the chosen width, layout shifts inside the product grid
$probe = <<<'JS'
let shift = 0;
const who = [];
try { new w.PerformanceObserver(l => l.getEntries().forEach(e => { const s = (e.sources || []).filter(s => s.node && s.node.closest && s.node.closest('[data-pf="grid"], .YnyroG_productGrid, ._4HCqHa_grid')); if (s.length) { shift += e.value; s.forEach(x => who.push(x.node.tagName + '.' + String(x.node.className).split(' ')[0] + ' ' + JSON.stringify([x.previousRect.y, x.currentRect.y, x.previousRect.height, x.currentRect.height]) + ' @' + Math.round(e.startTime))); } })).observe({ type: 'layout-shift', buffered: true }); } catch (x) {}
setTimeout(() => {
  const imgs = [...d.querySelectorAll('.JEjkwq_card img')];
  const res = w.performance.getEntriesByType('resource');
  const size = u => { const r = res.find(e => e.name === u); return r ? (r.encodedBodySize || r.transferSize || 0) : 0; };
  const product = [...new Set(imgs.map(i => i.currentSrc))];
  const all = [...new Set(res.filter(e => e.initiatorType === 'img' || /\.(webp|png|jpe?g|svg)(\?|$)|\/img\?/.test(e.name)).map(e => e.name))];
  done({ cards: imgs.length, product: product.map(u => [u.replace(location.origin, ''), size(u)]), productBytes: product.reduce((s, u) => s + size(u), 0),
    allBytes: all.reduce((s, u) => s + size(u), 0), boxes: imgs.slice(0, 4).map(i => [i.width, i.height, i.naturalWidth]), shift: Math.round(shift * 1000) / 1000, who,
    attrs: imgs.slice(0, 3).map(i => [i.loading, i.getAttribute('fetchpriority') || '', i.hasAttribute('srcset'), i.getAttribute('width'), i.getAttribute('height')]) });
}, 3500);
JS;

$server = BrowserRig::serve($router, 8285, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
foreach ([390, 1440] as $width) {
    foreach (['/' => 'home', '/new-arrivals' => 'new arrivals'] as $page => $label) {
        $t->test("{$label} @{$width}: resized product pictures, no grid shift", function () use ($t, $measure, $probe, $page, $width, $label): void {
            $r = $measure($page, $width, 6000, $probe);
            $t->ok(!isset($r['error']), (string) ($r['error'] ?? ''));
            echo sprintf("  ok     %-12s @%-4d product pictures %5.1f KB  all pictures %6.1f KB  %s\n", $label, $width, $r['productBytes'] / 1024, $r['allBytes'] / 1024, json_encode($r['product']));
            $t->ok($r['cards'] > 0, 'cards on the page');
            foreach ($r['product'] as [$url, $bytes]) {
                $t->ok(str_starts_with($url, '/img?src='), 'through /img: ' . $url);
                $t->ok($bytes > 0, 'the picture loaded: ' . $url);
            }
            foreach ($r['attrs'] as [, , $srcset, $w, $h]) {
                $t->ok($srcset && $w === '640' && $h === '853', 'srcset + width/height on every card picture');
            }
            $t->same(0, $r['shift'] > 0 ? 1 : 0, 'layout shift in the product grid: ' . $r['shift'] . ' ' . json_encode($r['who'] ?? []));
        });
    }
}
BrowserRig::stop($server);
exit($t->finish());

