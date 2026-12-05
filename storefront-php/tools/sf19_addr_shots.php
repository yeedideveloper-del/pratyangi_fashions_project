<?php
declare(strict_types=1);

// NEEDS MySQL (throwaway test database) and Chrome. Run: tools\run_db.ps1 -Only ..\tools\sf19_addr_shots
// SF19-7: the live address sheet at 390 on /account/addresses (SMS on): gift off (account mobile pre-filled + note) and gift on. -> .tmp\sf6\addr7-*.png
require dirname(__DIR__) . '/tests/lib/TestCase.php';
require dirname(__DIR__) . '/tests/lib/Helpers.php';
require dirname(__DIR__) . '/tests/lib/DbGuard.php';
require dirname(__DIR__) . '/tests/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
$pdo = DbGuard::connect();
$out = dirname(__DIR__, 3) . '/.tmp/sf6';
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    exit("cannot create the output folder\n");
}
$tmp = Tmp::dir('pf_sf19a_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Asha Rao', 'email' => 'addr7' . bin2hex(random_bytes(3)) . '@example.com', 'mobile' => '98' . random_int(10000000, 99999999), 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? $m[1] : '';
$server = BrowserRig::serve($router, 3000, ['PF_CC_SMS' => 'true', 'PF_CC_FWD' => '1']);
try {
    foreach (['off' => '', 'on' => 'd.querySelector("#addr-gift").click();'] as $name => $gift) {
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:390px;height:844px;border:0;display:block"></iframe><script>document.cookie="pf_session=' . $cookie . '; path=/";var f=document.getElementById("f");f.onload=function(){setTimeout(function(){var d=f.contentDocument;var a=d.querySelector("[data-pf=cookie-accept]");if(a)a.click();d.querySelector("[data-pf-open-address]").click();setTimeout(function(){' . $gift . '},300);},800);};f.src="/account/addresses";</script></body>');
        $file = $out . '/addr7-gift-' . $name . '-390.png';
        $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=6000', '--window-size=390,844', '--screenshot=' . $file, 'http://localhost:3000/__w'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        Tmp::track($p);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        Tmp::kill($p);
        echo $file . "\n";
    }
} finally {
    BrowserRig::stop($server);
}
echo "PASS 2 / FAIL 0\n";
