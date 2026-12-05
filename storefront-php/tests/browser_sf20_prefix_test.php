<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf20_prefix_test
// SF20 2: the "+91" text in every phone field (login Mobile OTP, signup email form, signup Mobile OTP) is vertically centred with the
// input's text (centres within 1px) at 320, 390 and 1440. The address dialog uses the same CSS rule (site.css :is(.mdI9xa_phone ...)).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_sf20_prefix_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_sf20_prefix_test');
$tmp = Tmp::dir('pf_sf20pre_');
$router = BrowserRig::router($tmp);
// prefix text centre (Range over the text) vs the input's text centre (a probe span with the input's font, centred like the input centres it)
$probe = <<<'JS'
const out = [];
d.querySelectorAll('.neurva_prefix, .mdI9xa_country').forEach(p => {
  const inp = p.parentElement.querySelector('input[type=tel]');
  for (let n = p; n && n !== d.body; n = n.parentElement) { if (n.hidden) n.hidden = false; if (w.getComputedStyle(n).display === 'none') n.style.display = 'block'; }
  const r = d.createRange(); r.selectNodeContents(p); const pr = r.getBoundingClientRect();
  const ib = inp.getBoundingClientRect(), cs = w.getComputedStyle(inp);
  const s = d.createElement('span'); s.textContent = '98765'; s.style.cssText = 'position:absolute;font:' + cs.font + ';line-height:normal';
  d.body.appendChild(s); const sh = s.getBoundingClientRect().height; s.remove();
  const inputTextMid = ib.top + parseFloat(cs.borderTopWidth) + parseFloat(cs.paddingTop) + (ib.height - parseFloat(cs.borderTopWidth) - parseFloat(cs.borderBottomWidth) - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom)) / 2;
  out.push({ id: inp.id, off: Math.round(((pr.top + pr.height / 2) - inputTextMid) * 10) / 10, h: Math.round(pr.height), sh: Math.round(sh) });
});
const tap = [...d.querySelectorAll('a, button')].slice(0, 20).map(e => w.getComputedStyle(e).webkitTapHighlightColor);
const press = [...d.styleSheets].some(s => { try { return [...s.cssRules].some(r => /:active/.test(r.selectorText || '') && /100vmax/.test(r.cssText)); } catch (e) { return false; } });
done({ fields: out, tap, press });
JS;
$measure = static function (string $page, int $width) use ($chrome, $tmp, $probe): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>const PAGE=' . json_encode($page)
        . ';const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(()=>{const d=f.contentDocument,w=f.contentWindow;try{' . $probe . '}catch(e){done({error:String(e)})}},1200);f.src=PAGE;</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8292/__w', $width + 20, 920, 20000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};

$server = BrowserRig::serve($router, 8292, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach (['/login', '/signup'] as $page) {
        foreach ([320, 390, 1440] as $width) {
            $t->test("{$page} @{$width}: +91 centred with the input text", function () use ($t, $measure, $page, $width): void {
                $r = $measure($page, $width);
                $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
                $t->ok(count($r['fields'] ?? []) >= 1, 'a phone field on the page');
                // SF20 6: no blue tap flash on links/buttons, our press tint rule is loaded
                $t->ok(($r['tap'] ?? []) !== [] && array_unique($r['tap']) === ['rgba(0, 0, 0, 0)'], 'tap highlight transparent: ' . implode('|', array_unique($r['tap'] ?? [])));
                $t->ok(($r['press'] ?? true) === false, 'SF30: no press tint rule (the maroon flash on tap is gone)');
                foreach ($r['fields'] as $f) {
                    echo "    {$page} @{$width} #{$f['id']}: offset {$f['off']}px\n";
                    $t->ok(abs($f['off']) <= 1.0, "#{$f['id']} +91 off by {$f['off']}px");
                }
            });
        }
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
