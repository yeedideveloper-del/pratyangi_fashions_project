<?php
declare(strict_types=1);

// EP4r/EP4s: /about renders, every about image answers 200, total image bytes <= 1.5 MB; screenshots at 390 / 1440.
// Run: tools\run_db.ps1 -Only about_images_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

$fails = 0; $passes = 0;
$ok = static function (string $name, bool $c) use (&$fails, &$passes): void { echo ($c ? 'ok ' : 'FAIL ') . $name . "\n"; $c ? $passes++ : $fails++; };
DbGuard::connect();
$tmp = Tmp::dir('pf_about_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 8295, ['PF_CC_SMS' => 'false']);
$base = 'http://127.0.0.1:8295';
$get = static function (string $url): array { $b = @file_get_contents($url); return [(int) (preg_match('#\s(\d{3})\s#', $http_response_header[0] ?? '', $m) ? $m[1] : 0), (string) $b]; };
try {
    [$code, $html] = $get("$base/about");
    $ok('/about 200', $code === 200 && str_contains($html, 'Our Story'));
    preg_match_all('#/assets/images/about/[\w.-]+#', $html . file_get_contents(dirname(__DIR__) . '/public/assets/site.css'), $m);
    $urls = array_values(array_unique($m[0]));
    $ok('about images referenced (' . count($urls) . ')', count($urls) >= 8);
    $total = 0;
    foreach ($urls as $u) { [$c, $b] = $get($base . $u); $total += strlen($b); $ok("$u 200 (" . round(strlen($b) / 1024) . ' KB)', $c === 200); }
    $ok('no old about JPG used', !preg_grep('#\.jpg$#', $urls));
    $ok('total image bytes ' . round($total / 1024) . ' KB <= 1536 KB', $total <= 1536 * 1024);
    $chrome = BrowserRig::chrome();
    $out = dirname(__DIR__) . '/.claude/snapshots/2026-11-23-ep4r-about-images/shots';
    is_dir($out) || mkdir($out, 0775, true);
    foreach ($chrome === null ? [] : [[390, 5200], [1440, 4200]] as [$w, $h]) {
        file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0\"><iframe src=\"/about\" onload=\"this.contentDocument.querySelectorAll('img').forEach(function(i){i.loading='eager'})\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe>");
        $file = "$out/about-$w.png";
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=8000', '--window-size=' . max($w, 600) . ',' . $h,
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, "$base/__w"], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        $ok('shot ' . basename($file), is_file($file));
    }
} finally {
    BrowserRig::stop($server);
}
echo "PASS $passes / FAIL $fails\n";
exit($fails === 0 ? 0 : 1);
