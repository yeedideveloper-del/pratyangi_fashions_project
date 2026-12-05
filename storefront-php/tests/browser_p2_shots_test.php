<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_p2_shots_test
// Not a pass/fail test: P2 pages at 1440 next to their Figma PNG (ours left) and at 375, into .claude\snapshots\p2\.
// Orders, account and order detail use the DEMO_UI preview orders (the test database has no real order).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome() ?? exit("SKIP: Chrome not found\n");
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$out = dirname(__DIR__) . '/.claude/snapshots/p2';
$figma = dirname(__DIR__, 2) . '/live-figma-screens';
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    exit("cannot create the output folder\n");
}
$tmp = Tmp::dir('pf_p2s_');
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['SMS_ENABLED' => 'false', 'MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Gaurav Kumar', 'email' => 'p2shots' . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
foreach ([['Home', '1-2-3, Madhapur Main Road', true], ['Office', 'Plot 2, Madhapur', false]] as [$type, $street, $def]) {
    $setup->handle(Helpers::request('POST', '/api/v1/addresses', ['Origin' => Helpers::ORIGIN, 'Cookie' => 'pf_session=' . rawurlencode($cookie)], ['label' => '', 'type' => $type, 'name' => 'Gaurav Kumar', 'phone' => '9876543210', 'alternatePhone' => '', 'house' => '1-2-3', 'street' => $street, 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081', 'isDefault' => $def]));
}
$router = BrowserRig::router($tmp);
$wrap = static function (string $path, int $w, int $h) use ($tmp): void {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><script>localStorage.setItem("pratyangi-demo-bag", JSON.stringify([{ id: "MOCK-SAR-001", quantity: 1 }, { id: "MOCK-SAR-002", quantity: 1 }]));'
        . 'localStorage.setItem("pratyangi-demo-wishlist", JSON.stringify(["MOCK-SAR-001", "MOCK-SAR-002", "MOCK-SAR-003"]));</script>'
        . '<iframe src="' . $path . '" style="width:' . $w . 'px;height:' . $h . 'px;border:0;display:block"></iframe>');
};
$shoot = static function (string $file, int $w, int $h, int $port) use ($chrome): bool {
    $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--force-prefers-reduced-motion', '--virtual-time-budget=7000', '--window-size=' . max($w, 600) . ',' . $h,
        '--user-data-dir=' . Tmp::profile(), '--screenshot=' . $file, 'http://127.0.0.1:' . $port . '/__w'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
    $p === false ?: proc_close($p);
    return is_file($file);
};
// [name, path, Figma PNG or '', needs DEMO_UI]
$pages = [['bag', '/bag', 'Pratyangi shopping bag.png', false], ['checkout', '/checkout', 'Pratyangi Fashions checkout Address.png', false], ['review', '/checkout/review', 'Pratyangi Fashions order review.png', false],
    ['addresses', '/account/addresses', 'Pratyangi Fashions Addresses.png', false], ['wishlist', '/wishlist', 'Pratyangi Fashions Wishlist.png', false],
    ['orders', '/account/orders', 'Pratyangi Fashions order dashboard.png', true], ['account', '/account', 'Pratyangi account dashboard.png', true], ['order-detail', '/account/orders/PF12343', '', true]];
foreach ([false, true] as $demo) {
    $port = $demo ? 8297 : 8296;
    $server = BrowserRig::serve($router, $port, ['PF_CC_SMS' => 'false', 'PF_CC_COOKIE' => $cookie, 'PF_CC_ALL' => '1', 'PF_CC_PAY' => '1', 'PF_TEST_DEMO_UI' => $demo ? 'true' : 'false']);
    try {
        foreach ($pages as [$name, $path, $png, $needDemo]) {
            if ($needDemo !== $demo) {
                continue;
            }
            foreach ([[375, 2400], [1440, 2600]] as [$w, $h]) {
                $ours = $tmp . '/' . $name . '-' . $w . '.png';
                $wrap($path, $w, $h);
                if (!$shoot($ours, $w, $h, $port)) {
                    echo "MISSING $name $w\n";
                    continue;
                }
                $a = imagecreatefrompng($ours);
                if ($w === 375) {
                    imagepng(imagecrop($a, ['x' => 0, 'y' => 0, 'width' => 375, 'height' => imagesy($a)]), $out . '/' . $name . '-375.png');
                } elseif ($png !== '') {
                    $b = imagecreatefrompng($figma . '/' . $png);
                    $bh = (int) round(imagesy($b) * 1440 / imagesx($b)); // Figma scaled to 1440 wide
                    $c = imagecreatetruecolor(1440 * 2 + 40, max(imagesy($a), $bh));
                    imagefill($c, 0, 0, imagecolorallocate($c, 255, 255, 255));
                    imagecopy($c, $a, 0, 0, 0, 0, imagesx($a), imagesy($a));
                    imagecopyresampled($c, $b, 1480, 0, 0, 0, 1440, $bh, imagesx($b), imagesy($b));
                    imagepng($c, $out . '/' . $name . '-1440-ours-vs-figma.png');
                } else {
                    imagepng($a, $out . '/' . $name . '-1440.png');
                }
                echo "shot $name $w\n";
            }
        }
    } finally {
        BrowserRig::stop($server);
    }
}
exit(0);
