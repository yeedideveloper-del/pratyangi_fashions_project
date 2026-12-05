<?php
declare(strict_types=1);

// NEEDS MySQL (see tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_email_verify_test
// P1 (replaces Fix B v43): SMS on, an email account (email NOT verified, no profile mobile). Checkout never asks to verify the email or a profile mobile.
// 1) a new delivery number: refused until its code (server guard) -> code -> address -> Place order -> order 1.
// 2) a second order to the same number: no code sent, no OTP, order 2. The profile mobile is never changed. FakeRazorpay, log SMS/mail (no network).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_email_verify_test: Chrome not found\n";
    exit(0);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('browser_email_verify_test');
$tmp = Tmp::dir('pf_ev_');
$router = BrowserRig::router($tmp);
$email = 'verify' . bin2hex(random_bytes(2)) . '@example.com';
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Verify Test', 'email' => $email, 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
$t->same(201, $signup->status(), 'email account created');
$number = '9' . substr((string) random_int(100000000, 999999999), 0, 9);
file_put_contents($tmp . '/wrap.html', '<!doctype html><body><pre id="out">running</pre><iframe id="f" style="width:1440px;height:900px"></iframe><script>
var out = document.getElementById("out"), f = document.getElementById("f"), log = [], N = ' . json_encode($number) . ';
function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
function load(url) { return new Promise(function (r) { f.onload = function () { r(); }; f.src = url; }); }
function q(s) { return f.contentDocument.querySelector(s); }
function post(u, b) { return fetch(u, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(b) }).then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { s: r.status, d: d }; }); }); }
async function smsCount() { var t = await (await fetch("/__sms")).text(); return (t.match(/\\b\\d{6}\\b/g) || []).length; }
async function pay(qty) {
  localStorage.setItem("pratyangi-demo-bag", JSON.stringify([{ id: "MOCK-SAR-001", quantity: qty }]));
  await load("/checkout/review"); await wait(1500);
  var p = q("[data-pf-pay]"); if (!p || p.disabled) return "pay=" + (p ? "disabled" : "none");
  p.click(); await wait(2500);
  return "note=" + ((q("[data-pf=pay-note]") || {}).textContent || "").trim();
}
(async function () {
  try {
    document.cookie = "pf_session=" + ' . json_encode(rawurlencode($cookie)) . ' + "; path=/";
    var a0 = await post("/api/v1/addresses", { label: "", name: "Verify Test", phone: N, alternatePhone: "", house: "1-2-3", street: "Madhapur Main Road", city: "Hyderabad", state: "Telangana", pincode: "500081", isDefault: true });
    log.push("addrBeforeOtp=" + a0.s);
    var before = await smsCount();
    var r1 = await post("/api/v1/numbers/otp/request", { phone: N, check: true }); log.push("req1=" + r1.s + (r1.d.verified ? " verified" : "") + (r1.d.sent ? " sent" : ""));
    var t = await (await fetch("/__sms")).text(), codes = t.match(/\b\d{6}\b/g) || [];
    var v = await post("/api/v1/numbers/otp/verify", { phone: N, code: codes.length ? codes[codes.length - 1] : "000000" }); log.push("verify=" + v.s);
    var a = await post("/api/v1/addresses", { label: "", name: "Verify Test", phone: N, alternatePhone: "", house: "1-2-3", street: "Madhapur Main Road", city: "Hyderabad", state: "Telangana", pincode: "500081", isDefault: true });
    log.push("address=" + a.s);
    await load("/checkout"); await wait(800);
    log.push("steps=" + f.contentDocument.querySelectorAll(".FVHMJa_steps li").length + " verifyBox=" + (q("[data-pf=pay-verify], .BVS4rq_notice") ? "yes" : "no") + " back=" + (q("[data-pf-step-back-link]") ? "yes" : "no"));
    log.push("first " + await pay(1));
    var mid = await smsCount();
    var r2 = await post("/api/v1/numbers/otp/request", { phone: N, check: true }); log.push("req2=" + r2.s + (r2.d.verified ? " verified" : "") + (r2.d.sent ? " sent" : ""));
    log.push("sms1=" + (mid - before) + " sms2=" + ((await smsCount()) - mid));
    log.push("second " + await pay(2));
  } catch (e) { log.push("script error " + e); }
  out.textContent = "RESULT " + log.join(" ;; ") + " END";
})();
</script></body>');
$port = 3000; // the one origin the test config allows (Helpers::ORIGIN)
$server = BrowserRig::serve($router, $port, ['PF_CC_SMS' => 'true', 'PF_CC_FWD' => '1', 'PF_CC_PAY' => '1', 'PF_CC_ALL' => '1', 'PF_CC_SMSLOG' => '1']);
$dom = BrowserRig::dump($chrome, $tmp . '/profile', 'http://localhost:' . $port . '/__w', 1500, 1000, 40000);
BrowserRig::stop($server);
preg_match('/RESULT (.*?) END/s', $dom, $m);
$result = $m[1] ?? 'no result';
$st = $pdo->prepare('SELECT c.email_verified_at IS NOT NULL AS v, c.mobile, COUNT(o.id) AS n FROM shop_customers c LEFT JOIN shop_orders o ON o.customer_id = c.id WHERE c.email = ? GROUP BY c.id');
$st->execute([$email]);
$row = $st->fetch(PDO::FETCH_ASSOC) ?: ['v' => 0, 'mobile' => null, 'n' => 0];
$t->test('P1: no email/profile gate; new delivery number -> OTP once -> order; same number again -> no OTP -> order', function () use ($t, $result, $row): void {
    $t->contains('address=201', $result, $result);
    $t->contains('steps=2 verifyBox=no back=yes', $result, $result);
    $t->ok(!str_contains($result, 'addrBeforeOtp=201'), 'a new delivery number is refused before its code: ' . $result);
    $t->contains('req1=200', $result, $result); // 'sent' is set only by the HTTP gateway; sms1=1 below proves the text
    $t->contains('verify=200', $result, $result);
    $t->contains('req2=200 verified', $result, 'second time: already verified, no code: ' . $result);
    $t->contains('sms1=1 sms2=0', $result, $result);
    $t->ok(!str_contains($result, 'first note=Please confirm') && !str_contains($result, 'second note=Please confirm'), 'no OTP asked after the first time: ' . $result);
    $t->ok((int) $row['v'] === 0, 'email never had to be verified');
    $t->ok($row['mobile'] === null, 'profile mobile untouched (got ' . var_export($row['mobile'], true) . ')');
    $t->ok((int) $row['n'] === 2, 'two orders created (got ' . $row['n'] . '): ' . $result);
});
exit($t->finish());
