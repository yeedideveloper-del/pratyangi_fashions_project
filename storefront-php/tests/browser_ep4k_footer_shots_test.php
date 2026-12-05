<?php
declare(strict_types=1);

// EP4k: site footer screenshots at 390 and 1440 (page scrolled to the bottom). PF_SHOT_TAG names the set (old/new). Not pass/fail.
// Run: tools\run_db.ps1 -Only browser_ep4k_footer_shots_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$tag = preg_replace('/\W/', '', getenv('PF_SHOT_TAG') ?: 'new');
$out = dirname(__DIR__) . '/.claude/snapshots/2026-11-23-ep4k-logo-update/shots';
is_dir($out) || mkdir($out, 0775, true);
DbGuard::connect();
$tmp = Tmp::dir('pf_ep4ks_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 8298, ['PF_CC_SMS' => 'false']);
try {
    foreach ([[390, 900], [1440, 600]] as [$w, $h]) {
        file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0\"><iframe src=\"/about\" onload=\"var f=this.contentDocument.querySelector('footer');f&&f.scrollIntoView()\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe>");
        $file = "$out/footer-$tag-$w.png";
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=8000', '--window-size=' . max($w, 600) . ',' . $h,
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8298/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        echo (is_file($file) ? 'saved ' : 'MISSING ') . basename($file) . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
