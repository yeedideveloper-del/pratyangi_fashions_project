<?php
declare(strict_types=1);

// UI8-D: full-length home screenshots at 390 and 1440, signed out, into .claude/snapshots/ui8d/. Run: tools\run_db.ps1 -DemoUi -Only ..\tools\ui8d_shots
require dirname(__DIR__) . '/tests/lib/TestCase.php';
require dirname(__DIR__) . '/tests/lib/Helpers.php';
require dirname(__DIR__) . '/tests/lib/BrowserRig.php';

$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
$out = dirname(__DIR__) . '/.claude/snapshots/ui8d';
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    exit("cannot create the output folder\n");
}
$tmp = Tmp::dir('pf_ui8d_');
$port = 8434;
$server = BrowserRig::serve(BrowserRig::router($tmp), $port, []);
try {
    foreach ([390 => 9000, 1440 => 7000] as $width => $height) {
        $file = $out . '/home-' . $width . '.png';
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=8000', '--window-size=' . $width . ',' . $height,
            '--screenshot=' . $file, 'http://127.0.0.1:' . $port . '/'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        Tmp::track($p);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        Tmp::kill($p);
        echo basename($file) . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
