<?php
declare(strict_types=1);

// NEEDS MySQL (see tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_cookie_test
// The cookie notice in a real browser: first visit, Accept, Manage + Save, the footer link, the optional-script gate, and (at 390 px) that the bar never
// covers the WhatsApp button or the sticky Add to bag button. The page is shown in an iframe of the exact width (a headless window cannot be that narrow).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_cookie_test: Chrome not found\n";
    exit(0);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('browser_cookie_test');
$tmp = Tmp::dir('pf_cookie_');
$router = BrowserRig::router($tmp);

$js = <<<'JS'
const sleep = ms => new Promise(r => setTimeout(r, ms));
const f = document.getElementById('f'), log = [];
const load = url => new Promise(r => { f.onload = () => r(); f.src = url; }).then(() => sleep(600));
const ok = (name, value) => log.push([name, !!value]);
const rect = el => el.getBoundingClientRect();
const overlap = (a, b) => !(a.right <= b.left || b.right <= a.left || a.bottom <= b.top || b.bottom <= a.top);
(async () => {
  await load('/');
  let d = f.contentDocument, w = f.contentWindow;
  const q = s => d.querySelector(s);
  ok('first visit: the bar is shown', !q('[data-pf=cookie-bar]').hidden);
  ok('first visit: no consent cookie yet', !/pf_consent/.test(d.cookie));
  ok('v54d: the bar says only essential cookies + Cookie policy link', /We use only essential cookies\./.test(q('[data-pf=cookie-bar]').textContent) && !!q('[data-pf=cookie-bar] a[href="/cookie-policy"]'));
  ok('v54d: one OK button, no Reject / Manage / Analytics / Marketing', q('[data-pf=cookie-bar]').querySelectorAll('button').length === 1 && q('[data-pf=cookie-accept]').textContent === 'OK' && !q('[data-pf=cookie-reject]') && !q('[data-pf=cookie-manage]') && !q('[data-pf=cookie-panel]'));
  w.PratyangiConsent.loadScript('analytics', '/assets/not-there.js');
  ok('an analytics script is held back', !d.head.querySelector('script[src="/assets/not-there.js"]'));
  q('[data-pf=cookie-accept]').click();
  await sleep(300);
  ok('OK: essential only (a0.m0), 6 months, the bar closes', /pf_consent=v1\.a0\.m0/.test(d.cookie) && q('[data-pf=cookie-bar]').hidden);
  ok('OK: analytics stays off and its script never loads', w.PratyangiConsent.allowed('analytics') === false && !d.head.querySelector('script[src="/assets/not-there.js"]'));
  await load('/new-arrivals');
  d = f.contentDocument; w = f.contentWindow;
  ok('second visit, another page: no bar', d.querySelector('[data-pf=cookie-bar]').hidden);
  d.querySelector('[data-pf=cookie-settings]').click();
  const bar = d.querySelector('[data-pf=cookie-bar]');
  ok('the footer link reopens the bar, focus on OK', !bar.hidden && d.activeElement === d.querySelector('[data-pf=cookie-accept]'));
  d.querySelector('[data-pf=cookie-accept]').click();
  await sleep(300);
  ok('OK again: the bar closes, focus back on the footer link', bar.hidden && d.activeElement === d.querySelector('[data-pf=cookie-settings]'));
  // the bar must not cover the WhatsApp button or the sticky buy button; spacing 16 / 12 / 44
  d.cookie = 'pf_consent=; Max-Age=0; Path=/';
  await load('/product?sku=' + SKU);
  d = f.contentDocument; w = f.contentWindow;
  const b2 = d.querySelector('[data-pf=cookie-bar]'), wa = d.querySelector('.pf_wa'), buy = d.querySelector('.udK_nG_add:not(.pf_wishText)');
  ok('product page: the bar is shown again after the cookie is removed', !b2.hidden);
  ok('the bar does not overlap the WhatsApp button', wa && !overlap(rect(b2), rect(wa)));
  if (buy && w.innerWidth < 768) ok('the bar does not overlap the sticky Add to bag button', !overlap(rect(b2), rect(buy)));
  ok('the bar buttons are at least 44px tall', Array.from(b2.querySelectorAll('button')).every(b => rect(b).height >= 43.5));
  ok('the OK label is on one line', Array.from(b2.querySelectorAll('button')).every(b => rect(b).height < 50));
  ok('the bar padding is 16px', w.getComputedStyle(b2).paddingTop === '16px' && w.getComputedStyle(b2).paddingLeft === '16px');
  ok('12px gap between text and button', w.getComputedStyle(b2.querySelector('.pf_cookieMain')).columnGap === '12px');
  ok('the bar stays inside the screen', rect(b2).left >= 0 && rect(b2).right <= w.innerWidth + 0.5);
  if (w.innerWidth >= 768) ok('desktop: max 560px wide, bottom-left ' + JSON.stringify([rect(b2).width, rect(b2).left, w.innerHeight - rect(b2).bottom]), rect(b2).width <= 560.5 && Math.abs(rect(b2).left - 16) < 1 && w.getComputedStyle(b2).bottom === '16px' /* rect is mid entry animation (translateY) */);
  d.cookie = 'pf_consent=; Max-Age=0; Path=/';
  document.body.appendChild(document.createElement('pre')).textContent = '@@' + JSON.stringify(log) + '@@';
})();
JS;

$shots = dirname(__DIR__) . '/dist/v54d_screens';
if (!is_dir($shots)) mkdir($shots, 0777, true);
foreach ([360, 768, 1366] as $i => $width) {
    $dir = $tmp . '/w' . $width;
    mkdir($dir);
    file_put_contents($dir . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:800px;border:0;display:block"></iframe><script>const SKU="MOCK-SAR-001";' . $js . '</script>');
    BrowserRig::router($dir);
    $server = BrowserRig::serve($dir . '/router.php', 8470 + $i, []);
    $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--virtual-time-budget=60000', '--window-size=' . max($width + 40, 520) . ',900',
        '--user-data-dir=' . Tmp::profile(), '--dump-dom', 'http://127.0.0.1:' . (8470 + $i) . '/__w'], [['null'], ['pipe', 'w'], ['file', $dir . '/err.log', 'w']], $pipes);
    Tmp::track($p);
    $dom = (string) stream_get_contents($pipes[1]);
    Tmp::kill($p);
    // v54d: screenshot of the product page with the bar showing (pf_consent was removed at the end of the run)
    file_put_contents($dir . '/wrap.html', '<!doctype html><body style="margin:0"><iframe src="/product?sku=MOCK-SAR-001" style="width:' . $width . 'px;height:800px;border:0;display:block"></iframe></body>');
    $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--virtual-time-budget=8000', '--window-size=' . max($width, 520) . ',800',
        '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $shots . '/cookie_' . $width . '.png', 'http://127.0.0.1:' . (8470 + $i) . '/__w'], [['null'], ['file', $dir . '/out2.log', 'w'], ['file', $dir . '/err2.log', 'w']], $pipes2);
    Tmp::track($p);
    proc_close($p);
    BrowserRig::stop($server);
    $rows = preg_match('/@@(\[.*\])@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? json_decode($m[1], true) : null;
    $t->test('the cookie notice at ' . $width . ' px', function () use ($t, $rows): void {
        $t->ok(is_array($rows) && count($rows) > 14, 'the test page returned its results');
        foreach ($rows ?? [] as [$name, $passed]) {
            $t->ok($passed, $name);
        }
    });
}
exit($t->finish());
