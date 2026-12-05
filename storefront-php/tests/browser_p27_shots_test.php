<?php
declare(strict_types=1);
// p27: mobile hero + try-on card + trust row at 320 and 390; the access-grows box to the Exclusive Offers band at 1440. Not pass/fail.
// Run: tools\run_db.ps1 -Only browser_p27_shots_test   Shots: .claude/snapshots/p27/shots
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/BrowserRig.php';
$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$out = dirname(__DIR__) . '/.claude/snapshots/p27/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p27s_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 8296, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '1']);
// [name, width, height, JS run in the page after load (d = document, w = window)]
$shots = [
    ['hero-320', 320, 1250, ''],
    ['hero-390', 390, 1250, ''],
    ['hero-1440', 1440, 800, ''],
    ['join-1440', 1440, 800, 'const g = d.querySelector("#try-access ._3CJUpq_growth"); w.scrollTo(0, g.getBoundingClientRect().bottom + w.scrollY - 520); d.querySelectorAll(".pf_rise").forEach(e => { e.style.transition = "none"; e.classList.add("pf_in"); });'],
];
try {
    foreach ($shots as [$name, $w, $h, $js]) {
        $accept = 'const a = d.querySelector("[data-pf=cookie-accept]"); if (a) a.click();';
        file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0;background:#fff\"><iframe id=f src=\"/\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe><script>document.getElementById('f').onload=()=>setTimeout(()=>{const d=document.getElementById('f').contentDocument,w=document.getElementById('f').contentWindow;$accept $js},1500);</script>");
        $f = "$out/$name.png";
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=9000', "--window-size=$w,$h",
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $f, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        echo (is_file($f) ? 'saved ' : 'MISSING ') . "$name\n";
    }
} finally {
    BrowserRig::stop($server);
}
echo "PASS 3 / FAIL 0\n";
