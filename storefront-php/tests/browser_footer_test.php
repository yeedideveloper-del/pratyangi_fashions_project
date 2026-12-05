<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_footer_test
// SF23 footer company block at 360 / 768 / 850 / 1280 (BrowserRig test address = "... Madhapur ..."):
// 1 phone, WhatsApp, email and hours never overlap each other
// 2 "Madhapur" and "Ramkuteer" are never split across lines
// 3 hours: one line from 768 up, at most 2 lines at 360
// Also writes footer screenshots at 360 / 850 / 1280 to E:\Testing fashion store\.tmp\sf23\.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_footer_test: Chrome not found\n";
    exit(0);
}
DbGuard::connect();
$t = new TestCase('browser_footer_test');
$tmp = Tmp::dir('pf_foot_');
$router = BrowserRig::router($tmp);
$out = dirname(__DIR__, 3) . '/.tmp/sf26';
$probe = <<<'JS'
const items = [...d.querySelectorAll('.pf_coReach > *')].map(e => ({ t: e.textContent.trim(), r: e.getBoundingClientRect() }));
const overlaps = [];
for (let i = 0; i < items.length; i++) for (let j = i + 1; j < items.length; j++) {
  const a = items[i].r, b = items[j].r;
  if (a.left < b.right - 0.5 && b.left < a.right - 0.5 && a.top < b.bottom - 0.5 && b.top < a.bottom - 0.5) overlaps.push(items[i].t + ' x ' + items[j].t);
}
const lines = (node, word) => { const i = node.textContent.indexOf(word); if (i < 0) return -1; const r = d.createRange(); r.setStart(node, i); r.setEnd(node, i + word.length);
  return new Set([...r.getClientRects()].map(x => Math.round(x.top))).size; };
const addr = d.querySelector('.pf_coAddr'), hours = d.querySelector('.pf_coHours > span');
const addrText = addr ? [...addr.childNodes].find(n => n.nodeType === 3 && n.textContent.includes('Madhapur')) : null;
const hr = hours ? d.createRange() : null; if (hr) hr.selectNodeContents(hours);
// SF26: WCAG contrast of every text node in the company block against the first opaque background behind it (the footer)
const rgb = s => (s.match(/[\d.]+/g) || []).map(Number);
const lum = c => { const [r, g, b] = c.slice(0, 3).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
const bgOf = el => { for (let n = el; n; n = n.parentElement) { const c = rgb(w.getComputedStyle(n).backgroundColor); if (c.length === 3 || (c[3] ?? 1) > 0.99) return c; } return [255, 255, 255]; };
const company = d.querySelector('[data-pf="company"]'), walker = company ? d.createTreeWalker(company, NodeFilter.SHOW_TEXT) : null, contrast = [];
for (let n = walker && walker.nextNode(); n; n = walker.nextNode()) { if (!n.textContent.trim()) continue; const el = n.parentElement, fg = rgb(w.getComputedStyle(el).color), bg = bgOf(el), [a, b] = [lum(fg), lum(bg)].sort((x, y) => y - x);
  contrast.push({ t: n.textContent.trim().slice(0, 30), ratio: Math.round((a + 0.05) / (b + 0.05) * 100) / 100, bg: bg.join(',') }); }
// SF26-6: the left x of each wrapped line (address, CIN, GSTIN): line 2 must start under line 1
const lineLefts = el => { const r = d.createRange(); r.selectNodeContents(el); const by = {}; [...r.getClientRects()].forEach(x => { if (x.width < 1) return; const k = Math.round(x.top); by[k] = Math.min(by[k] ?? 1e9, x.left); });
  return Object.keys(by).map(Number).sort((a, b) => a - b).map(k => Math.round(by[k] * 10) / 10); };
const starts = [...d.querySelectorAll('[data-pf="company"] .pf_coAddr, [data-pf="company"] .pf_coId')].map(e => ({ t: e.textContent.trim().slice(0, 12), lefts: lineLefts(e) }));
const clock = d.querySelector('.pf_coHours svg'), phone = d.querySelector('.pf_coReach > a[href^="tel:"]');
done({ starts, contrast,clockColor: clock ? w.getComputedStyle(clock).color : null, hoursColor: hours ? w.getComputedStyle(hours).color : null, phoneColor: phone ? w.getComputedStyle(phone).color : null, n: items.length, overlaps, madhapur: addrText ? lines(addrText, 'Madhapur') : -1, ramkuteer: addrText ? lines(addrText, 'Ramkuteer') : -1,
  hours: hr ? new Set([...hr.getClientRects()].map(x => Math.round(x.top))).size : -1, wide: d.documentElement.scrollWidth <= w.innerWidth });
JS;
// SF27 phones: one left edge, icon centre = text first-line centre, 12-24px from the last footer text to the fixed bars, nothing below the footer
$mobileProbe = <<<'JS'
w.scrollTo(0, 1e6); await new Promise(r => setTimeout(r, 600)); w.scrollTo(0, 1e6); await new Promise(r => setTimeout(r, 300));
const co = d.querySelector('[data-pf="company"]'), foot = d.querySelector('footer.f_viWW_footer');
const firstText = el => { const tw = d.createTreeWalker(el, NodeFilter.SHOW_TEXT); for (let n = tw.nextNode(); n; n = tw.nextNode()) { if (n.textContent.trim()) { const r = d.createRange(); r.selectNodeContents(n); return r.getClientRects()[0]; } } return null; };
const rows = [co.querySelector('h3'), co.querySelector('.pf_coAddr'), ...co.querySelectorAll('.pf_coId'), ...co.querySelectorAll('.pf_coReach > *')].map(e => ({ t: e.textContent.trim().slice(0, 14), left: Math.round((e.closest('.pf_coReach') ? e.getBoundingClientRect().left : firstText(e).left) * 10) / 10 }));
const icons = [...co.querySelectorAll('.pf_coReach > *')].map(e => { const i = [...e.children].find(c => /^(svg|img)$/i.test(c.tagName) && c.checkVisibility()), tx = firstText(e);
  if (!i || !tx) return { t: e.textContent.trim().slice(0, 14), off: null }; const ib = i.getBoundingClientRect();
  return { t: e.textContent.trim().slice(0, 14), w: Math.round(ib.width), off: Math.round(((ib.top + ib.height / 2) - (tx.top + tx.height / 2)) * 10) / 10, gap: Math.round((tx.left - ib.right) * 10) / 10 }; });
const copy = d.querySelector('.f_viWW_copyright'), cr = d.createRange(); cr.selectNodeContents(copy); const copyBottom = cr.getBoundingClientRect().bottom;
const bars = [...d.querySelectorAll('body *')].filter(e => { const cs = w.getComputedStyle(e); if (cs.position !== 'fixed' || !e.checkVisibility()) return false; const b = e.getBoundingClientRect(); return b.height > 0 && b.bottom >= w.innerHeight - 1 - 200 && b.width >= w.innerWidth * 0.5 && b.bottom > w.innerHeight * 0.6; });
const barsTop = Math.min(...bars.map(e => e.getBoundingClientRect().top));
const fb = foot.getBoundingClientRect();
const [ad, c1, c2] = [co.querySelector('.pf_coAddr'), ...co.querySelectorAll('.pf_coId')].map(e => e.getBoundingClientRect());
done({ addrToCin: Math.round((c1.top - ad.bottom) * 10) / 10, cinToGstin: Math.round((c2.top - c1.bottom) * 10) / 10, rows, icons, gap:Math.round((barsTop - copyBottom) * 10) / 10, bars: bars.map(e => e.className.toString().split(' ')[0]), footBottom: Math.round(fb.bottom), innerH: w.innerHeight, below: Math.round(d.documentElement.scrollHeight - (w.scrollY + fb.bottom)) });
JS;
$measure = static function (int $width, string $page = '/privacy', ?string $js = null) use ($chrome, $tmp, $probe): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $width . 'px;height:900px;border:0"></iframe><script>'
        . 'const f=document.getElementById("f");const done=o=>{document.body.appendChild(document.createElement("pre")).textContent="@@"+JSON.stringify(o)+"@@"};'
        . 'f.onload=()=>setTimeout(async()=>{const d=f.contentDocument,w=f.contentWindow;try{const a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();' . ($js ?? $probe) . '}catch(e){done({error:String(e)})}},1500);f.src=' . json_encode($page) . ';</script>');
    $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://127.0.0.1:8296/__w', $width + 20, 920, 20000);
    return preg_match('/@@(\{.*\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (json_decode($m[1], true) ?: ['error' => 'bad json']) : ['error' => 'no answer from Chrome'];
};

$server = BrowserRig::serve($router, 8296, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach ([360, 768, 850, 1280, 1440] as $width) {
        $t->test("footer company block @{$width}: no overlap, no split words, hours lines", function () use ($t, $measure, $width): void {
            $r = $measure($width);
            $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
            $t->same(4, $r['n'] ?? 0, 'phone, WhatsApp, email, hours in the contact row');
            $t->same([], $r['overlaps'] ?? ['?'], 'contact items overlap');
            $t->same(1, $r['madhapur'] ?? 0, '"Madhapur" on one line');
            $t->same(1, $r['ramkuteer'] ?? 0, '"Ramkuteer" on one line');
            $t->ok(($r['hours'] ?? 9) >= 1 && $r['hours'] <= ($width >= 768 ? 1 : 2), 'hours lines: ' . ($r['hours'] ?? '?'));
            $t->ok(($r['wide'] ?? false) === true, 'no sideways scroll');
            $addr = $r['starts'][0]['lefts'] ?? [];
            if (in_array($width, [360, 850, 1440], true)) {
                $t->ok(count($addr) >= 2, 'SF26-6: the address wraps at ' . $width . ' (lines: ' . count($addr) . ')');
            }
            foreach ($r['starts'] ?? [] as $s) {
                foreach ($s['lefts'] as $i => $x) {
                    $t->ok(abs($x - $s['lefts'][0]) <= 1, 'SF26-6: ' . $s['t'] . ' line ' . ($i + 1) . ' starts under line 1: ' . json_encode($s['lefts']));
                }
            }
            $t->ok(count($r['contrast'] ?? []) >= 8, 'company text nodes measured: ' . count($r['contrast'] ?? []));
            $low = array_filter($r['contrast'] ?? [], static fn (array $c): bool => $c['ratio'] < 4.5);
            $t->same([], array_values($low), 'SF26: every company text has contrast >= 4.5 (lowest ' . min(array_column($r['contrast'] ?? [['ratio' => 0]], 'ratio')) . ')');
            $t->ok(($r['phoneColor'] ?? null) !== null && $r['hoursColor'] === $r['phoneColor'] && $r['clockColor'] === $r['phoneColor'], 'SF26: hours text and clock icon in the phone/email colour: ' . json_encode([$r['phoneColor'] ?? null, $r['hoursColor'] ?? null, $r['clockColor'] ?? null]));
            echo '       lowest contrast @' . $width . ': ' . min(array_column($r['contrast'] ?? [['ratio' => 0]], 'ratio')) . "\n";
        });
    }
    foreach ([360, 390] as $width) {
        foreach (['home' => '/', 'product page' => '/product?sku=MOCK-SAR-001'] as $label => $page) {
            $t->test("SF27 phone footer @{$width} {$label}: one left edge, icons centred, 12-24px above the fixed bars, nothing below", function () use ($t, $measure, $mobileProbe, $width, $page): void {
                $r = $measure($width, $page, $mobileProbe);
                $t->ok(!isset($r['error']), 'probe: ' . ($r['error'] ?? ''));
                $lefts = array_column($r['rows'] ?? [], 'left');
                $t->ok(count($lefts) === 8 && max($lefts) - min($lefts) <= 1, 'company rows share a left x: ' . json_encode($r['rows'] ?? null));
                foreach ($r['icons'] ?? [] as $i) {
                    $t->ok($i['off'] !== null && abs($i['off']) <= 2 && $i['w'] === 20 && abs($i['gap'] - 10) <= 1, 'icon 20px, 10px gap, centred on the first text line: ' . json_encode($i));
                }
                $t->ok(abs(($r['addrToCin'] ?? 0) - 12) <= 1 && abs(($r['cinToGstin'] ?? 0) - 8) <= 1, 'address to CIN 12px, CIN to GSTIN 8px: ' . json_encode([$r['addrToCin'] ?? null, $r['cinToGstin'] ?? null]));
                $t->ok(($r['gap'] ?? -1) >= 12 && $r['gap'] <= 24, 'gap from the last footer text to the fixed bars: ' . json_encode([$r['gap'] ?? null, $r['bars'] ?? null]));
                $t->ok(($r['below'] ?? 9) <= 1 && ($r['footBottom'] ?? 0) >= ($r['innerH'] ?? 1) - 1, 'nothing below the footer: ' . json_encode([$r['below'] ?? null, $r['footBottom'] ?? null, $r['innerH'] ?? null]));
                echo '       bottom gap @' . $width . ' ' . $page . ': ' . ($r['gap'] ?? '?') . "px\n";
            });
        }
    }
    if (is_dir($out) || mkdir($out, 0775, true)) {
        foreach (['home-360' => [360, '/'], 'product-360' => [360, '/product?sku=MOCK-SAR-001']] as $name => [$w, $page]) {
            $file = $out . '/footer-' . $name . '.png';
            file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" src="' . $page . '" style="width:' . $w . 'px;height:1000px;border:0;display:block"></iframe><script>f.onload=()=>{const a=f.contentDocument.querySelector("[data-pf=cookie-accept]");if(a)a.click();f.contentWindow.scrollTo(0,1e6);setTimeout(()=>f.contentWindow.scrollTo(0,1e6),800)}</script>');
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=6000', '--window-size=600,1000',
                '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
            $p === false ?: proc_close($p);
            echo (is_file($file) ? 'shot ' : 'MISSING ') . $file . "\n";
        }
        foreach ([360, 850, 1440] as $w) {
            $file = $out . '/footer-' . $w . '.png';
            // the page sits in an exact-width iframe scrolled to its end, so the shot shows the footer
            file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" src="/privacy" style="width:' . $w . 'px;height:1000px;border:0;display:block"></iframe><script>f.onload=()=>{const a=f.contentDocument.querySelector("[data-pf=cookie-accept]");if(a)a.click();f.contentWindow.scrollTo(0,1e6)}</script>');
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=6000', '--window-size=' . max($w, 600) . ',1000',
                '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
            $p === false ?: proc_close($p);
            echo (is_file($file) ? 'shot ' : 'MISSING ') . $file . "\n";
        }
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
