<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_p1_shots_test
// Not a pass/fail test: P1 bag, checkout and review at 1440, each next to its Figma PNG, into .claude\snapshots\p1\ (ours left, Figma right).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$out = dirname(__DIR__) . '/.claude/snapshots/p1';
$figma = dirname(__DIR__, 2) . '/live-figma-screens';
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    exit("cannot create the output folder\n");
}
$tmp = Tmp::dir('pf_p1s_');
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['SMS_ENABLED' => 'false', 'MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Gaurav Kumar', 'email' => 'p1shots' . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
foreach ([['Home', '1-2-3, Madhapur Main Road', true], ['Office', 'Plot 2, Madhapur', false]] as [$type, $street, $def]) {
    $setup->handle(Helpers::request('POST', '/api/v1/addresses', ['Origin' => Helpers::ORIGIN, 'Cookie' => 'pf_session=' . rawurlencode($cookie)], ['label' => '', 'type' => $type, 'name' => 'Gaurav Kumar', 'phone' => '9876543210', 'alternatePhone' => '', 'house' => '1-2-3', 'street' => $street, 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081', 'isDefault' => $def]));
}
$router = BrowserRig::router($tmp);
$server = BrowserRig::serve($router, 8296, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => $cookie, 'PF_CC_ALL' => '1', 'PF_CC_PAY' => '1']);
$pages = [['bag', '/bag', 'Pratyangi shopping bag.png'], ['checkout', '/checkout', 'Pratyangi Fashions checkout Address.png'], ['review', '/checkout/review', 'Pratyangi Fashions order review.png']];
try {
    foreach ($pages as [$name, $path, $png]) {
        $ours = $tmp . '/' . $name . '.png';
        $h = 2600;
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><script>localStorage.setItem("pratyangi-demo-bag", JSON.stringify([{ id: "MOCK-SAR-001", quantity: 1 }, { id: "MOCK-SAR-002", quantity: 1 }]));</script><iframe src="' . $path . '" style="width:1440px;height:' . $h . 'px;border:0;display:block"></iframe>');
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=6000', '--window-size=1440,' . $h,
            '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $ours, 'http://127.0.0.1:8296/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
        $p === false ?: proc_close($p);
        if (!is_file($ours)) {
            echo "MISSING $name\n";
            continue;
        }
        $a = imagecreatefrompng($ours);
        $b = imagecreatefrompng($figma . '/' . $png);
        $bw = 1440; $bh = (int) round(imagesy($b) * 1440 / imagesx($b)); // Figma scaled to 1440 wide
        $c = imagecreatetruecolor(1440 * 2 + 40, max(imagesy($a), $bh));
        imagefill($c, 0, 0, imagecolorallocate($c, 255, 255, 255));
        imagecopy($c, $a, 0, 0, 0, 0, imagesx($a), imagesy($a));
        imagecopyresampled($c, $b, 1480, 0, 0, 0, $bw, $bh, imagesx($b), imagesy($b));
        imagepng($c, $out . '/' . $name . '-1440-ours-vs-figma.png');
        echo 'shot ' . $name . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
exit(0);
