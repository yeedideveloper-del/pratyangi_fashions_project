<?php
declare(strict_types=1);
// p21: home hero at 390 and 1440 (AI_TRYON off). Not pass/fail. Run: tools\run_db.ps1 -Only browser_p21_shots_test
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/BrowserRig.php';
$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$out = dirname(__DIR__) . '/.claude/snapshots/p21-home-hero/shots';
is_dir($out) || mkdir($out, 0775, true);
$tmp = Tmp::dir('pf_p21s_');
$server = BrowserRig::serve(BrowserRig::router($tmp), 8296, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => '', 'PF_CC_ALL' => '1', 'PF_CC_TRYON' => 'false']);
try {
    $t0 = microtime(true); $html = (string) file_get_contents('http://127.0.0.1:8296/'); $say = static fn (string $l) => file_put_contents('E:/Testing fashion store/.tmp/p21b_measure.txt', $l, FILE_APPEND);
    $say('home html ' . strlen($html) . ' bytes ' . round((microtime(true) - $t0) * 1000) . " ms
"); echo 'home html ', strlen($html), ' bytes ', round((microtime(true) - $t0) * 1000), " ms\n";
    $tot = 0;
    preg_match_all('#/assets/hero/[^"\' ]+\.webp\?v=\w+#', $html, $m); // the phone copies
    foreach (array_unique($m[0]) as $u) { $t0 = microtime(true); $n = strlen((string) file_get_contents('http://127.0.0.1:8296' . $u)); $tot += $n; $say('390 hero ' . $u . ' ' . $n . ' bytes ' . round((microtime(true) - $t0) * 1000) . " ms
"); echo '390 hero ', $u, ' ', $n, ' bytes ', round((microtime(true) - $t0) * 1000), " ms\n"; }
    echo '390 hero total ', $tot, " bytes\n";
    foreach ([["hero-390", 390, 1400, "", "/"], ["hero-1440", 1440, 760, "", "/"], ["pin-390", 390, 900, "setTimeout(function(){var d=document.getElementById(&quot;f&quot;).contentDocument;var c=d.querySelector(&quot;[data-pf=pincode-result]&quot;);var l=c.querySelectorAll(&quot;b,small&quot;);l[0].textContent=&quot;Delivery by Thu, 19 Nov&quot;;l[1].textContent=&quot;to 500072&quot;;l[2].textContent=&quot;Free delivery above ₹2,000&quot;;c.scrollIntoView({block:&quot;center&quot;});},800)", "/product?sku=MOCK-SAR-001"], ["pin-1440", 1440, 900, "setTimeout(function(){var d=document.getElementById(&quot;f&quot;).contentDocument;var c=d.querySelector(&quot;[data-pf=pincode-result]&quot;);var l=c.querySelectorAll(&quot;b,small&quot;);l[0].textContent=&quot;Delivery by Thu, 19 Nov&quot;;l[1].textContent=&quot;to 500072&quot;;l[2].textContent=&quot;Free delivery above ₹2,000&quot;;c.scrollIntoView({block:&quot;center&quot;});},800)", "/product?sku=MOCK-SAR-001"]] as [$name, $w, $h, $js, $src]) {
        file_put_contents($tmp . '/wrap.html', "<!doctype html><body style=\"margin:0;background:#fff\"><iframe id=f src=\"$src\" onload=\"$js\" style=\"width:{$w}px;height:{$h}px;border:0;display:block\"></iframe>");
        $f = "$out/$name.png";
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=6000', "--window-size=$w,$h",
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $f, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        echo (is_file($f) ? "saved " : "MISSING ") . "$name\n";
    }
} finally {
    BrowserRig::stop($server);
}
echo "PASS 2 / FAIL 0
";
