<?php
declare(strict_types=1);

// EP3f in a real Chrome (BrowserRig, mock catalogue, AI_TRYON_ENABLED=false): the "launching soon" popup (modal, focus, Close, focus back,
// one popup only), the Add to cart popup on a phone (one element on fast double clicks, View cart / Continue shopping, error style, Esc)
// and the desktop toast (no Continue button, hides after 3 s), the search panel (no category links before typing, typing still suggests).
// NEEDS MySQL (throwaway, tests/lib/DbGuard.php) and Chrome. Run: tools\run_db.ps1 -Only browser_ep3f_ux_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_ep3f_ux_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_ep3f_ux_test');
$tmp = Tmp::dir('pf_ep3f_');
$router = BrowserRig::router($tmp);
$port = 8297;
$server = BrowserRig::serve($router, $port, ['PF_CC_AI' => 'false']);
$run = static function (int $width, string $probe) use ($chrome, $tmp, $port): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" src="/" style="width:' . $width . 'px;height:820px;border:0"></iframe><script>'
        . 'const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};const sleep=ms=>new Promise(r=>setTimeout(r,ms));'
        . 'f.onload=()=>setTimeout(async()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . $probe . '}catch(e){done({error:String(e)})}},1500);</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:' . $port . '/__w', $width + 20, 840, 20000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};
try {
    $phone = $run(390, <<<'JS'
const o = {};
const t = d.querySelector('.pf_heroBtn[data-pf-trysoon]'); t.focus(); t.click();
const dl = d.querySelector('dialog.pf_soonDlg');
o.soonOpen = !!dl && dl.open; o.soonModal = !!dl && dl.matches(':modal'); o.soonText = dl ? dl.querySelector('p').textContent : '';
o.soonFocus = d.activeElement ? d.activeElement.textContent : ''; o.comingSoon = /coming soon/i.test(d.body.innerText);
dl.querySelector('button').click(); await sleep(50);
o.soonClosed = !dl.open; o.focusBack = d.activeElement === t;
d.querySelectorAll('[data-pf-trysoon]')[2].click(); o.soonCount = d.querySelectorAll('dialog.pf_soonDlg').length; o.soonReopen = dl.open; dl.close();
const b = d.querySelector('[data-pf="add-to-bag"]'); b.click(); b.click();
const n = d.querySelectorAll('.pf_cartNote'); o.noteCount = n.length; const x = n[0];
o.phone = x.classList.contains('pf_cartNotePhone'); o.title = x.querySelector('.pf_cartNoteTitle').textContent; o.name = x.querySelector('.pf_cartNoteName').textContent;
o.viewHref = x.querySelector('.pf_cartNoteView').getAttribute('href'); o.viewShown = x.querySelector('.pf_cartNoteView').offsetParent !== null; o.moreShown = x.querySelector('.pf_cartNoteMore').offsetParent !== null;
await sleep(400); const r = x.getBoundingClientRect(); const cw = d.documentElement.clientWidth, ch = d.documentElement.clientHeight; o.rect = [r.left, r.right, r.bottom, cw, ch].map(Math.round); o.atBottom = Math.abs(r.bottom - ch) < 2 && Math.round(r.left) === 0 && r.right >= cw - 16; // headless desktop Chrome keeps a 15px classic scrollbar beside a fixed element
await sleep(3300); o.stillShown = !x.hidden;
x.querySelector('.pf_cartNoteMore').click(); o.hiddenAfterContinue = x.hidden;
d.dispatchEvent(new w.CustomEvent('pf:bag-added', { detail: { ok: false, message: 'Only 1 available.' } }));
o.errClass = x.classList.contains('pf_cartNoteErr'); o.errTitle = x.querySelector('.pf_cartNoteTitle').textContent; o.errLine = x.querySelector('.pf_cartNoteName').textContent;
o.errViewHidden = x.querySelector('.pf_cartNoteView').offsetParent === null; o.errButton = x.querySelector('.pf_cartNoteMore').textContent;
d.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape' })); o.escHidden = x.hidden;
d.querySelector('[data-pf="search-open"]').click(); await sleep(300);
const pop = d.querySelector('[data-pf="search-popular"]');
o.searchLinks = [...pop.querySelectorAll('a')].filter(a => a.offsetParent !== null).map(a => a.textContent.trim());
const i = d.getElementById('catalog-search'); i.value = 'silk'; i.dispatchEvent(new w.Event('input', { bubbles: true })); await sleep(900);
o.typed = [...d.querySelectorAll('[data-pf="search-live"] a')].filter(a => a.offsetParent !== null).map(a => a.textContent.trim()).slice(0, 6);
o.popularHiddenWhileTyping = pop.hidden;
done(o);
JS);
    $t->test('AI try-on OFF: TRY NOW opens ONE modal "launching soon" popup, focus on Close, Close returns focus, no Coming soon text', function () use ($t, $phone): void {
        $t->same(null, $phone['error'] ?? null, 'ran');
        $t->ok($phone['soonOpen'] && $phone['soonModal'], 'open as a modal dialog (Esc closes, page behind inert)');
        $t->same('Virtual try-on is launching soon. Stay tuned!', $phone['soonText']);
        $t->same('Close', $phone['soonFocus'], 'focus on Close');
        $t->ok($phone['soonClosed'] && $phone['focusBack'], 'Close closes, focus back on the button');
        $t->ok($phone['soonCount'] === 1 && $phone['soonReopen'], 'another try button reuses the same popup');
        $t->ok(!$phone['comingSoon'], 'no Coming soon on the page');
    });
    $t->test('Add to cart on a phone: one bottom popup on a fast double click, name, View cart + Continue shopping, stays until closed', function () use ($t, $phone): void {
        $t->same(1, $phone['noteCount'] ?? 0, 'one popup element');
        $t->ok($phone['phone'] && $phone['atBottom'], 'bottom popup, full width ' . json_encode($phone['rect'] ?? null));
        $t->same('Added to cart', $phone['title']);
        $t->ok($phone['name'] !== '', 'product name: ' . $phone['name']);
        $t->ok($phone['viewHref'] === '/bag' && $phone['viewShown'] && $phone['moreShown'], 'View cart (/bag) + Continue shopping');
        $t->ok($phone['stillShown'] && $phone['hiddenAfterContinue'], 'stays 3 s+, Continue shopping closes it');
    });
    $t->test('Add to cart error: same element, error style, no View cart, Close; Esc closes', function () use ($t, $phone): void {
        $t->ok($phone['errClass'] && $phone['errTitle'] === 'Could not add to cart' && $phone['errLine'] === 'Only 1 available.', 'error style + message');
        $t->ok($phone['errViewHidden'] && $phone['errButton'] === 'Close', 'no View cart, Close');
        $t->ok($phone['escHidden'], 'Esc closes');
    });
    $t->test('search panel: before typing only the saree list (mock: "View all sarees"), no category links; typing still suggests', function () use ($t, $phone): void {
        $t->same(['View all sarees'], $phone['searchLinks'], 'no category chips/links before typing');
        $t->ok(in_array('Pure Silk Saree', $phone['typed'], true) || in_array('Bangalore Silk Saree', $phone['typed'], true), 'typing "silk" suggests: ' . implode(', ', $phone['typed']));
        $t->ok($phone['popularHiddenWhileTyping'], 'the before-typing list hides while typing');
    });

    $desk = $run(1280, <<<'JS'
const o = {};
const b = d.querySelector('[data-pf="add-to-bag"]'); b.click(); b.click(); b.click();
const n = d.querySelectorAll('.pf_cartNote'); o.noteCount = n.length; const x = n[0];
o.phone = x.classList.contains('pf_cartNotePhone'); o.title = x.querySelector('.pf_cartNoteTitle').textContent;
o.viewShown = x.querySelector('.pf_cartNoteView').offsetParent !== null; o.moreShown = x.querySelector('.pf_cartNoteMore').offsetParent !== null;
const r = x.getBoundingClientRect(); o.topRight = r.top < 140 && w.innerWidth - r.right <= 40;
await sleep(1000); o.shownAt1s = !x.hidden; await sleep(2600); o.hiddenAt36s = x.hidden;
done(o);
JS);
    $t->test('Add to cart on desktop: one toast top-right with View cart (no Continue), hides after 3 s, even after fast clicks', function () use ($t, $desk): void {
        $t->same(null, $desk['error'] ?? null, 'ran');
        $t->same(1, $desk['noteCount'] ?? 0, 'one toast element after 3 fast clicks');
        $t->ok(!$desk['phone'] && $desk['topRight'], 'toast top-right');
        $t->ok($desk['title'] === 'Added to cart' && $desk['viewShown'] && !$desk['moreShown'], 'View cart link only');
        $t->ok($desk['shownAt1s'] && $desk['hiddenAt36s'], 'auto-hides after 3 s');
    });
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
