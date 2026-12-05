<?php
declare(strict_types=1);

// p16 B5: home full page at 390/320/767/1440 against the LOCAL scratch ERP (127.0.0.1:8097). Not pass/fail. PF_P16_TAG names the shot set (before/after).
// Run: .tmp\erp_p13_run.ps1 -SeedOnly -Shots browser_p16_shots_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/BrowserRig.php';

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$erpCfg = require (string) getenv('PF_P9_ERP_CONFIG'); // test-only keys, never printed
$tag = getenv('PF_P16_TAG') ?: 'after';
$out = dirname(__DIR__) . '/.claude/snapshots/2026-11-16-p16b/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p16s_');
$router = BrowserRig::router($tmp);
$server = BrowserRig::serve($router, 8296, ['PF_CC_SMS' => 'false', 'PF_CC_ALL' => '1', 'PF_CC_PAY' => '1',
    'PF_CC_ERP_URL' => 'http://127.0.0.1:8097', 'PF_CC_ERP_KEY' => $erpCfg['api']['catalogue_key'], 'PF_CC_ERP_OKEY' => $erpCfg['api']['order_ingest_key']]);
try {
    foreach ([[390, 9000], [320, 9500], [767, 8000], [1440, 7000]] as [$w, $h]) {
        file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0\"><iframe src=\"/\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe>");
        $file = "$out/home-$w-$tag.png";
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=9000', '--window-size=' . max($w, 600) . ',' . $h,
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        echo (is_file($file) ? 'saved ' : 'MISSING ') . basename($file) . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
