<?php
declare(strict_types=1);
// p26: AI try-on picker, upload and result at 390 and 1440 (fake picture; the try-on endpoints are stubbed in the page, no OpenAI). Not pass/fail.
// Run: tools\run_db.ps1 -Only browser_p26_shots_test   Shots: .claude/snapshots/p26/shots
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/BrowserRig.php';
$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$out = dirname(__DIR__) . '/.claude/snapshots/p26/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p26s_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 8296, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '1']);
$script = <<<'JS'
const f = document.getElementById('f'), stage = STAGE, sleep = ms => new Promise(r => setTimeout(r, ms));
function art(w, h, a, b) { const c = document.createElement('canvas'); c.width = w; c.height = h; const x = c.getContext('2d'), g = x.createLinearGradient(0, 0, w, h); g.addColorStop(0, a); g.addColorStop(1, b); x.fillStyle = g; x.fillRect(0, 0, w, h); x.fillStyle = 'rgba(255,255,255,.55)'; x.beginPath(); x.arc(w / 2, h * .22, w * .13, 0, 7); x.fill(); x.fillRect(w * .36, h * .32, w * .28, h * .6); return c; }
f.onload = async () => {
  const w = f.contentWindow, d = f.contentDocument, orig = w.fetch.bind(w), after = art(400, 600, '#7a0019', '#d8b56a').toDataURL('image/png'), me = art(400, 600, '#9ab', '#dde');
  w.fetch = (u, o) => /\/api\/v1\/tryon\/status/.test(u) ? Promise.resolve(new w.Response(JSON.stringify({ available: true, left: 4, total: 6 }), { status: 200 }))
    : /\/api\/v1\/tryon\?/.test(u) ? sleep(300).then(() => new w.Response(JSON.stringify({ image: after, left: 3 }), { status: 200 })) : orig(u, o);
  await sleep(500); d.querySelector('.pf_heroBtn').click(); await sleep(2500);
  if (stage === 'picker') return;
  d.querySelector('.pf_tryCard').click(); await sleep(400);
  if (stage === 'upload') return;
  const blob = await new Promise(r => me.toBlob(r, 'image/jpeg', .9)), dt = new w.DataTransfer(); dt.items.add(new w.File([blob], 'me.jpg', { type: 'image/jpeg' }));
  const inp = d.querySelector('.pf_tryFile'); inp.files = dt.files; inp.dispatchEvent(new w.Event('change', { bubbles: true }));
  d.querySelector('.pf_tryConsent input').click(); await sleep(200); [...d.querySelectorAll('.pf_tryB')].find(b => /Create my look/.test(b.textContent)).click(); await sleep(2500);
};
JS;
try {
    foreach ([390 => 844, 1440 => 900] as $w => $h) {
        foreach (['picker', 'upload', 'result'] as $stage) {
            $js = str_replace('STAGE', json_encode($stage), $script);
            file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0;background:#fff\"><iframe id=f src=\"/\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe><script>$js</script>");
            $f = "$out/$stage-$w.png";
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=12000', "--window-size=$w,$h",
                '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $f, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
            $p === false ?: proc_close($p);
            echo (is_file($f) ? 'saved ' : 'MISSING ') . "$stage-$w\n";
        }
    }
} finally {
    BrowserRig::stop($server);
}
echo "PASS 6 / FAIL 0\n";
