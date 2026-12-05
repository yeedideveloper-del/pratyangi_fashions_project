<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf20_topbar_test
// SF20 5: the top-bar message is centred on the full page width (within 2px of the bar's centre, the logo's centre) at 768, 1024, 1440, 1920;
// the right links stay at the right edge and the text never overlaps them. 390 is checked for no overlap only (links hidden on phones).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_sf20_topbar_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_sf20_topbar_test');
$tmp = Tmp::dir('pf_sf20bar_');
$router = BrowserRig::router($tmp);
// every message is measured (rotation shows one at a time): text rect via a Range, clipped to its p
$probe = <<<'JS'
const bar = d.querySelector('.pf_topbar').getBoundingClientRect(), links = d.querySelector('.pf_topbarLinks');
const lr = links.checkVisibility() ? links.getBoundingClientRect() : null;
const logo = d.querySelector('header a[href="/"] img, header img');
const lg = logo ? logo.getBoundingClientRect() : null;
const msgs = [...d.querySelectorAll('.pf_ann p')].map(p => { const r = d.createRange(); r.selectNodeContents(p); const tr = r.getBoundingClientRect(), pr = p.getBoundingClientRect();
  const left = Math.max(tr.left, pr.left), right = Math.min(tr.right, pr.right); return { left, right, mid: (left + right) / 2, cut: p.scrollWidth > p.clientWidth + 1 }; });
done({ barMid: bar.left + bar.width / 2, barRight: bar.right, linksLeft: lr ? lr.left : null, linksRight: lr ? lr.right : null, logoMid: lg ? lg.left + lg.width / 2 : null, msgs });
JS;
$measure = static function (int $width) use ($chrome, $tmp, $probe): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>const PAGE="/";'
        . 'const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow;try{' . $probe . '}catch(e){done({error:String(e)})}},1200);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8293/__w', $width + 20, 920, 20000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};

$server = BrowserRig::serve($router, 8293, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach ([390, 768, 1024, 1440, 1920] as $width) {
        $t->test("top bar @{$width}: message centred on the page, links right, no overlap", function () use ($t, $measure, $width): void {
            $r = $measure($width);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            $t->ok(count($r['msgs'] ?? []) >= 1, 'a message');
            foreach ($r['msgs'] as $i => $m) {
                $t->ok($m['right'] - $m['left'] > 20, "message {$i} visible");
                if ($r['linksLeft'] !== null) {
                    $t->ok($m['right'] <= $r['linksLeft'] - 8, "message {$i} ends " . round($r['linksLeft'] - $m['right']) . 'px before the links');
                }
                if ($width >= 768 && !$m['cut']) {
                    $t->ok(abs($m['mid'] - $r['barMid']) <= 2, "message {$i} centre off by " . round($m['mid'] - $r['barMid'], 1) . 'px');
                }
            }
            if ($width >= 768) {
                $t->ok($r['linksLeft'] !== null && $r['barRight'] - $r['linksRight'] <= 80, 'links at the right edge');
                $t->ok($r['logoMid'] === null || abs($r['logoMid'] - $r['barMid']) <= 2, 'the logo shares the centre');
            }
        });
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
