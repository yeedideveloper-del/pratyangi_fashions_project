<?php
declare(strict_types=1);

// NEEDS MySQL (throwaway, tests/lib/DbGuard.php) and Chrome. Run: tools\run_db.ps1 -Only browser_v54_delivery_test
// v54: the "Delivers to <pin>, <city> · by <date> · ₹<charge>" line in a real browser (shop's mock ERP, Shiprocket not set = zone map):
// guest with no pin, guest with the last typed pin (localStorage), signed in = the default address pin, the bag's Shipping cell for 3 items = the zone sum,
// checkout Delivery Options. Screenshots 390 + 1280 into dist\v54_screens\. Exit 0 = all checks passed.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;
use Pratyangi\Shipping\Zones;

$t = new TestCase('browser_v54_delivery_test');
$chrome = BrowserRig::chrome() ?? exit("Chrome not found\n");
$pdo = DbGuard::connect();
$out = dirname(__DIR__) . '/dist/v54_screens';
if (!is_dir($out) && !mkdir($out, 0775, true)) { exit("cannot create the output folder\n"); }
$tmp = Tmp::dir('pf_v54_');
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$email = 'v54' . bin2hex(random_bytes(3)) . '@example.com';
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Asha Rao', 'email' => $email, 'mobile' => '98' . random_int(10000000, 99999999), 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? $m[1] : '';
// the address straight into the test database (the address form wants an SMS code for a new number)
$pdo->prepare("INSERT INTO shop_customer_addresses(customer_id,type,label,recipient_name,phone,house,street,city,state,pincode,is_default) SELECT id,'Home','','Asha Rao','9876543210','12','MG Road','New Delhi','Delhi','110001',1 FROM shop_customers WHERE email = ?")->execute([$email]);
$t->test('setup: a signed-in customer with a default address in 110001 (zone C)', function () use ($t, $cookie, $pdo, $email): void {
    $st = $pdo->prepare('SELECT COUNT(*) FROM shop_customer_addresses a JOIN shop_customers c ON c.id = a.customer_id WHERE c.email = ? AND a.is_default = 1');
    $st->execute([$email]);
    $t->ok($cookie !== '' && (int) $st->fetchColumn() === 1, 'session + default address');
});
$eta = '(Mon|Tue|Wed|Thu|Fri|Sat), \d{1,2} [A-Z][a-z]{2}'; // the test server keeps its own clock: the date's form only, never a Sunday
$port = 3000; // the signed-in cookie (Secure) is kept on localhost with PF_CC_FWD, as in tools/sf38_shots.php
$server = BrowserRig::serve(BrowserRig::router($tmp), $port, ['PF_CC_AI' => 'false', 'PF_CC_FWD' => '1', 'PF_CC_SMSLOG' => '1'] /* the address API needs an SMS gateway: the fake one */);
$base = 'http://localhost:' . $port;
/** Opens $path in an iframe after $setupJs ran on the same origin; returns the iframe's [data-pf=...] texts once settled. */
$read = static function (string $path, string $setupJs, array $sel) use ($tmp, $chrome, $base): array {
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body><iframe id="f" width="390" height="900"></iframe><pre id="o"></pre><script>try{localStorage.clear();sessionStorage.clear();}catch(e){}' . $setupJs
        . 'const f=document.getElementById("f");f.onload=()=>setTimeout(()=>{const d=f.contentDocument,o={};' . json_encode($sel) . '.forEach(s=>{const n=d.querySelector(s);o[s]=n?n.textContent.trim():null;});document.getElementById("o").textContent="@@"+JSON.stringify(o)+"@@";},2500);f.src=' . json_encode($path) . ';</script>');
    $dom = BrowserRig::dump($chrome, '', $base . '/__w', 1280, 900, 9000);
    return preg_match('/@@(\{.*?\})@@/s', html_entity_decode($dom, ENT_QUOTES), $m) === 1 ? (array) json_decode($m[1], true) : [];
};
$line = '[data-pf="pin-text"]';
$guestCookie = 'document.cookie="pf_session=; path=/; max-age=0";';
$signedIn = 'document.cookie="pf_session=' . $cookie . '; path=/";';
try {
    $t->test('guest, no pin yet: "Enter pincode for delivery date & charge"', function () use ($t, $read, $line, $guestCookie): void {
        $t->same('Enter pincode for delivery date & charge', $read('/product?sku=MOCK-DUP-001', $guestCookie, [$line])[$line] ?? null);
    });
    $t->test('guest: the last typed pin (localStorage) is remembered: 781001 = zone E, ₹140 for one ₹599 dupatta', function () use ($t, $read, $line, $guestCookie, $eta): void {
        $got = (string) ($read('/product?sku=MOCK-DUP-001', $guestCookie . 'localStorage.setItem("pf_pin","781001");', [$line])[$line] ?? '');
        $t->ok(preg_match('/^Delivers to 781001 · by ' . $eta . ' · ₹140$/u', $got) === 1, $got);
    });
    $t->test('guest: at or above ₹2,000 = FREE delivery (Kanjivaram ₹11,499)', function () use ($t, $read, $line, $guestCookie): void {
        $t->contains('· FREE delivery', (string) ($read('/product?sku=MOCK-SAR-001', $guestCookie . 'localStorage.setItem("pf_pin","500072");', [$line])[$line] ?? ''));
    });
    $t->test('signed in: the default address pin (110001, zone C ₹100) wins over an old typed pin', function () use ($t, $read, $line, $signedIn, $eta): void {
        $got = (string) ($read('/product?sku=MOCK-DUP-001', $signedIn . 'localStorage.setItem("pf_pin","781001");', [$line])[$line] ?? '');
        $t->ok(preg_match('/^Delivers to 110001 · by ' . $eta . ' · ₹100$/u', $got) === 1, $got);
    });
    $t->test('bag: 3 dupattas (₹1,797) to 500072 = zone A 90 + 2 x 50 = ₹190 in the Shipping cell and on the line', function () use ($t, $read, $line, $guestCookie): void {
        $r = $read('/bag', $guestCookie . 'localStorage.setItem("pf_pin","500072");localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"MOCK-DUP-001",quantity:3}]));', [$line, '[data-pf="shipping"]']);
        $t->same('₹190', $r['[data-pf="shipping"]'] ?? null);
        $t->contains('· ₹190', (string) ($r[$line] ?? ''));
    });
    $t->test('checkout Delivery Options: the default address pincode\'s charge and date', function () use ($t, $read, $signedIn, $eta): void {
        $r = $read('/checkout', $signedIn . 'localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"MOCK-DUP-001",quantity:1}]));', ['[data-pf="ship-option"]', '[data-pf="shipping"]']);
        $t->ok(preg_match('/^₹100 · by ' . $eta . ' · to 110001$/u', (string) ($r['[data-pf="ship-option"]'] ?? '')) === 1, json_encode($r, JSON_UNESCAPED_UNICODE));
        $t->same('₹100', $r['[data-pf="shipping"]'] ?? null);
    });
    // screenshots: product line (guest 500072), bag (3 items), checkout Delivery Options (signed in)
    $shots = ['product' => ['/product?sku=MOCK-DUP-001', $guestCookie . 'localStorage.setItem("pf_pin","500072");', 'q("[data-pf=pincode]")'],
        'bag' => ['/bag', $guestCookie . 'localStorage.setItem("pf_pin","500072");localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"MOCK-DUP-001",quantity:3}]));', 'q("[data-pf=shipping]")'],
        'checkout' => ['/checkout', $signedIn . 'localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"MOCK-DUP-001",quantity:1}]));', 'q("#delivery-title")']];
    foreach ($shots as $name => [$path, $js, $focus]) {
        foreach ([390 => 900, 1280 => 800] as $w => $h) {
            file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><style>html{overflow:hidden}</style><iframe id="f" width="' . $w . '" height="' . $h . '" style="border:0;display:block"></iframe><script>try{localStorage.clear();sessionStorage.clear();}catch(e){}' . $js
                . 'const f=document.getElementById("f"),q=s=>f.contentDocument.querySelector(s);f.onload=()=>setTimeout(()=>{const a=q("[data-pf=cookie-accept]");if(a)a.click();q("head").insertAdjacentHTML("beforeend","<style>*{transition:none!important;animation:none!important}</style>");const n=' . $focus . ';if(n)n.scrollIntoView({block:"center"});},2500);f.src=' . json_encode($path) . ';</script>');
            $file = $out . '/' . $name . '-' . $w . '.png';
            $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=9000', '--window-size=' . $w . ',' . $h, '--screenshot=' . $file, $base . '/__w'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            Tmp::track($p); stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); Tmp::kill($p);
            $t->test("screenshot $name-$w", function () use ($t, $file): void { $t->ok(is_file($file) && filesize($file) > 5000, basename($file)); });
        }
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
