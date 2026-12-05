<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_sf22_shots
// Not a pass/fail test: the whole home page (SF22, every Figma section) at 390 and 1440 into E:\Testing fashion store\.tmp\sf22\, to compare with Figma.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
DbGuard::connect();
$out = dirname(__DIR__, 3) . '/.tmp/sf22';
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    exit("cannot create the output folder\n");
}
$tmp = Tmp::dir('pf_sf22s_');
$router = BrowserRig::router($tmp);
$server = BrowserRig::serve($router, 8295, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '0']);
try {
    foreach ([[390, 9800], [1440, 9200]] as [$w, $h]) {
        $file = $out . '/home-' . $w . '.png';
        // headless Chrome will not make a window narrower than ~500px: the page goes in an iframe of the exact width (as the layout tests do)
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe src="/" style="width:' . $w . 'px;height:' . $h . 'px;border:0;display:block"></iframe>');
        // cookie bar off so it does not cover the footer; reduced motion so every section is drawn at once
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=6000', '--window-size=' . max($w, 600) . ',' . $h,
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8295/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        echo (is_file($file) ? 'shot ' : 'MISSING ') . basename($file) . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
exit(0);
