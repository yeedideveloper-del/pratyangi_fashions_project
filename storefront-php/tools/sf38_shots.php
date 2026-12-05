<?php
declare(strict_types=1);

// NEEDS MySQL (throwaway test database) and Chrome. Run: tools/run_db.ps1 -Only ../tools/sf38_shots
// SF38: /wishlist (2 saved sarees) and /account (phone menu at 390) at 390 + 1440 -> .tmpsf38*.png
require dirname(__DIR__) . '/tests/lib/TestCase.php';
require dirname(__DIR__) . '/tests/lib/Helpers.php';
require dirname(__DIR__) . '/tests/lib/DbGuard.php';
require dirname(__DIR__) . '/tests/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
$pdo = DbGuard::connect();
$pdo->exec((string) file_get_contents(dirname(__DIR__) . '/sql/014_reviews.sql'));
$out = dirname(__DIR__, 3) . '/.tmp/sf38';
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    exit("cannot create the output folder\n");
}
$tmp = Tmp::dir('pf_sf38_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Asha Rao', 'email' => 'sf38' . bin2hex(random_bytes(3)) . '@example.com', 'mobile' => '98' . random_int(10000000, 99999999), 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? $m[1] : '';
$shots = ['wishlist' => '/wishlist', 'account-menu' => '/account'];
$server = BrowserRig::serve($router, 3000, ['PF_CC_FWD' => '1']);
$n = 0;
try {
    foreach ($shots as $name => $path) {
        foreach ([390, 1440] as $w) {
            file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $w . 'px;height:1400px;border:0;display:block"></iframe><script>document.cookie="pf_session=' . $cookie . '; path=/";try{localStorage.setItem("pratyangi-demo-wishlist",JSON.stringify(["MOCK-SAR-001","MOCK-SAR-002"]));}catch(e){}var f=document.getElementById("f");f.onload=function(){setTimeout(function(){var d=f.contentDocument;var a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();},800);};f.src=' . json_encode($path) . ';</script></body>');
            $file = $out . '/' . $name . '-' . $w . '.png';
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=6000', '--window-size=' . $w . ',1400', '--screenshot=' . $file, 'http://localhost:3000/__w'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            Tmp::track($p);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            Tmp::kill($p);
            $n += is_file($file) ? 1 : 0;
            echo (is_file($file) ? '' : 'MISSING ') . $file . "\n";
        }
    }
} finally {
    BrowserRig::stop($server);
    DbGuard::clean($pdo);
}
echo 'PASS ' . $n . ' / FAIL ' . (count($shots) * 2 - $n) . "\n";
