<?php
declare(strict_types=1);

// CART-UX-1: on /bag, "−" at qty 1 removes the line, a fixed "Removed · Undo" bar (no layout shift) puts it back at qty 1; the bag badge follows;
// navigator.vibrate(12) on remove-by-minus when it exists, and no JS error when it does not (iPhone). 1440 with vibrate, 320 without.
// NEEDS MySQL (the router reuses the browser rig) and Google Chrome. Run: tools\run_db.ps1 -Only browser_cart_ux_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_cart_ux_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_cart_ux_test');
$tmp = Tmp::dir('pf_cartux_');
$router = BrowserRig::router($tmp);

$js = <<<'JS'
const f = document.getElementById('f'), out = {};
const wait = ms => new Promise(r => setTimeout(r, ms));
localStorage.setItem('pratyangi-demo-bag', JSON.stringify([{ id: 'MOCK-SAR-001@101', quantity: 1, colourId: 101, colourName: 'Maroon' }]));
f.onload = async () => {
  try {
    await wait(2500);
    const w = f.contentWindow, d = f.contentDocument, errs = [];
    w.addEventListener('error', e => errs.push(String(e.message)));
    let buzz = 0;
    if (NOVIBE) delete w.Navigator.prototype.vibrate; else w.Navigator.prototype.vibrate = () => { buzz++; return true; };
    const badge = () => { const b = d.querySelector('[data-pf="bag-count"]'); return b ? (b.hidden ? '' : b.textContent) : 'none'; };
    out.before = badge();
    const minus = d.querySelector('[data-pf-bag-page] [role="group"] button'); // the bag line's "−"
    out.minusLabel = minus ? minus.getAttribute('aria-label') : null; if (!minus) out.dbg = (d.querySelector('[data-pf-bag-page] main, [data-pf-bag-page]').innerText || '').replace(/s+/g, ' ').slice(0, 600);
    minus.click();
    await wait(400);
    const bar = d.querySelector('[data-pf="undo-bar"]');
    out.lines = JSON.parse(w.localStorage.getItem('pratyangi-demo-bag') || '[]').length;
    out.bar = bar ? bar.textContent : null;
    out.fixed = bar ? w.getComputedStyle(bar).position : null;
    out.badgeRemoved = badge();
    const h1 = d.documentElement.scrollHeight;
    bar.remove(); out.shift = d.documentElement.scrollHeight - h1; d.body.appendChild(bar); // the bar adds no height
    bar.querySelector('[data-pf="undo"]').click();
    await wait(400);
    const back = JSON.parse(w.localStorage.getItem('pratyangi-demo-bag') || '[]');
    out.back = back.map(l => l.id + ':' + l.quantity).join(',');
    out.barGone = !d.querySelector('[data-pf="undo-bar"]');
    out.badgeBack = badge();
    out.buzz = buzz; out.errs = errs;
  } catch (e) { out.fail = String(e); }
  document.body.appendChild(document.createElement('pre')).textContent = '@@' + JSON.stringify(out) + '@@';
};
f.src = '/bag';
JS;
foreach ([[1440, false], [320, true]] as [$width, $noVibe]) {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>const NOVIBE=' . json_encode($noVibe) . ';' . $js . '</script>');
    $server = BrowserRig::serve($router, 8271, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '1']);
    $dom = BrowserRig::dump($chrome, $tmp . '/profile' . $width, 'http://127.0.0.1:8271/__w', $width + 40, 900, 20000);
    BrowserRig::stop($server);
    $r = preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? json_decode($m[1], true) : ['fail' => 'no answer from Chrome'];
    $t->test($width . 'px' . ($noVibe ? ' without navigator.vibrate' : '') . ': minus at 1 removes, Undo restores qty 1, badge follows, fixed bar', function () use ($t, $r, $noVibe): void {
        $t->same(null, ($r['fail'] ?? null) === null ? null : $r['fail'] . ' / ' . ($r['dbg'] ?? ''));
        $t->same('1', $r['before'], 'badge 1 before');
        $t->contains('Remove ', (string) $r['minusLabel']);
        $t->same(0, $r['lines'], 'removed from the bag');
        $t->same('Removed · Undo', $r['bar']);
        $t->same('fixed', $r['fixed'], 'toast style: fixed');
        $t->same(0, $r['shift'], 'no layout shift');
        $t->same('', $r['badgeRemoved'], 'badge hidden at 0');
        $t->same('MOCK-SAR-001@101:1', $r['back'], 'undo = qty 1');
        $t->ok($r['barGone'], 'bar gone after undo');
        $t->same('1', $r['badgeBack']);
        $t->same($noVibe ? 0 : 1, $r['buzz'], 'vibrate once only when it exists');
        $t->same([], $r['errs'], 'no JS error');
    });
}
exit($t->finish());
