<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_v52_address_test
// v52 P0: a new customer (no saved address, SMS on) at 360 / 390 / 1280: Checkout > Add New Address > steps 1-3 > Save
// -> address listed + selected -> Review -> Pay (FakeRazorpay). Tapping Next/Save while a field is bad never does nothing:
// it shows a message on the first bad field (and focuses it). Edit address: Save with an emptied field shows its message.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_v52_address_test: Chrome not found\n";
    exit(0);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('browser_v52_address_test');
$tmp = Tmp::dir('pf_v52_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$port = 3000; // the one origin the test config allows (Helpers::ORIGIN)

$walk = <<<'JS'
var f = document.getElementById("f"), log = [];
function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
function load(url) { return new Promise(function (r) { f.onload = function () { f.onload = null; setTimeout(r, 900); }; f.src = url; }); }
function reloaded() { return new Promise(function (r) { f.onload = function () { f.onload = null; setTimeout(r, 900); }; }); }
function q(s) { return f.contentDocument.querySelector(s); }
function fill(k, v) { var el = q("[data-pf-field=" + k + "]"); el.value = v; el.dispatchEvent(new Event("input", { bubbles: true })); el.dispatchEvent(new Event("change", { bubbles: true })); }
function post(u, b) { return fetch(u, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(b) }).then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { s: r.status, d: d }; }); }); }
// what the shopper sees after a tap: the first visible error text, and which field has focus
function seen() { var e = Array.prototype.find.call(f.contentDocument.querySelectorAll("[data-pf-error]"), function (p) { return !p.hidden && p.textContent && p.checkVisibility(); }); var a = f.contentDocument.activeElement; return (e ? e.getAttribute("data-pf-error") + ":" + e.textContent.trim() : "none") + " focus=" + (a && a.getAttribute("data-pf-field") || "-"); }
function step() { return (q("[data-pf-step-no]") || {}).textContent; }
(async function () {
  try {
    document.cookie = "pf_session=" + COOKIE + "; path=/";
    localStorage.setItem("pratyangi-demo-bag", JSON.stringify([{ id: "MOCK-SAR-001", quantity: 1 }]));
    var r = await post("/api/v1/numbers/otp/request", { phone: N, check: true });
    var codes = (await (await fetch("/__sms")).text()).match(/\b\d{6}\b/g) || [];
    var v = await post("/api/v1/numbers/otp/verify", { phone: N, code: codes.length ? codes[codes.length - 1] : "000000" });
    log.push("proved=" + r.s + "/" + v.s);
    await load("/checkout");
    log.push("empty=" + (q("[data-pf-address-empty]") ? "yes" : "no"));
    q("[data-pf-open-address]").click(); await wait(600);
    var next = q("[data-pf-step-next]"), save = q("[data-pf-modal-save]");
    fill("phone", "");
    next.click(); await wait(300); log.push("s1empty step=" + step() + " " + seen());
    fill("name", "New Buyer"); fill("phone", "12345"); next.click(); await wait(300); log.push("s1phone step=" + step() + " " + seen());
    fill("phone", N); next.click(); await wait(300); log.push("s1unverified step=" + step() + " " + seen());
    q("[data-pf-verify]").click(); await wait(1200);
    log.push("tick=" + (q("[data-pf-verified]").hidden ? "no" : "yes"));
    next.click(); await wait(400); log.push("s1ok step=" + step());
    fill("pincode", "12"); next.click(); await wait(300); log.push("s2pin step=" + step() + " " + seen());
    fill("pincode", "500081"); fill("city", ""); next.click(); await wait(300); log.push("s2city step=" + step() + " " + seen());
    fill("city", "Hyderabad"); fill("state", "Telangana"); next.click(); await wait(400); log.push("s2ok step=" + step() + " arriveSaveDisabled=" + save.disabled);
    save.click(); await wait(300); log.push("s3empty " + seen());
    fill("house", "123456"); fill("street", "Hyd");
    q("[data-pf-type-label=Office]").click();
    var def = q("[data-pf-field=isDefault]"); if (!def.checked) def.click();
    var off = q("[data-pf-field=offers]"); if (!off.checked) off.click();
    log.push("more=" + (q(".pf_moreDetails").open ? "open" : "closed") + " saveDisabled=" + save.disabled);
    var back = q("[data-pf-step-back]"); back.click(); await wait(300); log.push("back step=" + step()); next.click(); await wait(300);
    var l = reloaded(); save.click(); await Promise.race([l, wait(6000)]);
    var picked = q("[data-pf-address-list] input[type=radio]:checked");
    log.push("listed=" + f.contentDocument.querySelectorAll("[data-pf-address-id]").length + " selected=" + (picked ? "yes" : "no") + " office=" + (f.contentDocument.body.textContent.indexOf("Office") >= 0 ? "yes" : "no"));
    // edit: an emptied required field is never a dead Save
    var edit = q("[data-pf-edit-address], [data-pf-address-edit], .FVHMJa_addressEdit, [data-pf-edit]");
    if (edit) {
      edit.click(); await wait(600);
      next = q("[data-pf-step-next]"); fill("name", ""); var tries = 0; while (step() !== "3" && tries++ < 3) { next.click(); await wait(300); }
      log.push("edit name step=" + step() + " " + seen());
      q("[data-pf-modal-close]").click(); await wait(500);
    } else log.push("edit=none");
    var c = q("[data-pf-continue]"); var l2 = reloaded(); c.click(); await Promise.race([l2, wait(6000)]);
    log.push("path=" + f.contentWindow.location.pathname);
    await wait(800);
    var p = q("[data-pf-pay]"); log.push("pay=" + (p ? (p.disabled ? "disabled" : "enabled") : "none"));
    if (p && !p.disabled) { p.click(); await wait(2500); log.push("note=" + ((q("[data-pf=pay-note]") || {}).textContent || "").trim() + " opened=" + (f.contentWindow.__rzpOpened ? "yes" : "no")); }
  } catch (e) { log.push("ERROR " + e); }
  var out = document.createElement("pre"); out.textContent = "@@" + JSON.stringify(log) + "@@"; document.body.appendChild(out);
})();
JS;

$server = BrowserRig::serve($router, $port, ['PF_CC_SMS' => 'true', 'PF_CC_FWD' => '1', 'PF_CC_PAY' => '1', 'PF_CC_ALL' => '1', 'PF_CC_SMSLOG' => '1']);
try {
    foreach (getenv("PF_V52_W") ? [(int) getenv("PF_V52_W")] : [360, 390, 1280] as $w) {
        $signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'New Buyer', 'email' => 'v52_' . $w . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
        $cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? $m[1] : '';
        $number = '9' . substr((string) random_int(100000000, 999999999), 0, 9);
        // a fake Razorpay Checkout so Pay can be pressed with no network: it records that it opened
        $fakeRzp = 'window.Razorpay=function(o){this.open=function(){window.__rzpOpened=true;};this.on=function(){};};';
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $w . 'px;height:820px;border:0"></iframe><script>var COOKIE=' . json_encode($cookie) . ',N=' . json_encode($number) . ';'
            . 'document.getElementById("f").addEventListener("load",function(){try{var s=this.contentDocument.createElement("script");s.textContent=' . json_encode($fakeRzp) . ';this.contentDocument.head.appendChild(s);}catch(e){}});' . $walk . '</script></body>');
        $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://localhost:' . $port . '/__w', $w + 20, 860, 30000);
        $log = preg_match('/@@(\[.*\])@@/s', html_entity_decode($dom, ENT_QUOTES), $mm) === 1 ? (json_decode($mm[1], true) ?: []) : ['no answer from Chrome'];
        $all = implode(' ;; ', $log);
        echo "  @{$w}: {$all}\n";
        $t->test("@{$w}: new customer adds an address in 3 steps, it is selected, Review, Pay opens Razorpay", function () use ($t, $all): void {
            $t->ok(!str_contains($all, 'ERROR'), $all);
            $t->contains('proved=200/200', $all, $all);
            $t->contains('empty=yes', $all, 'no saved address at the start');
            $t->contains('tick=yes', $all, $all);
            $t->contains('saveDisabled=false', $all, 'Save is enabled once the visible fields are valid');
            $t->contains('listed=1 selected=yes office=yes', $all, $all);
            $t->contains('path=/checkout/review', $all, $all);
            $t->contains('pay=enabled', $all, $all);
            $t->contains('opened=yes', $all, 'Pay opens Razorpay Checkout');
        });
        $t->test("@{$w}: a tap on Next/Save with a bad field shows a message on that field and focuses it", function () use ($t, $all): void {
            $t->contains('s1empty step=1 name:', $all, $all);
            $t->contains('s1phone step=1 phone:', $all, $all);
            $t->contains('focus=phone', $all, $all);
            $t->contains('s1unverified step=1 phone:', $all, $all);
            $t->contains('s1ok step=2', $all, $all);
            $t->contains('s2pin step=2 pincode:', $all, $all);
            $t->contains('focus=pincode', $all, $all);
            $t->contains('s2city step=2 city:', $all, $all);
            $t->contains('s2ok step=3', $all, $all);
            $t->contains('s3empty house:', $all, $all);
            $t->contains('back step=2', $all, $all);
            $t->contains('edit name step=1 name:', $all, 'edit: emptied name -> message ' . $all);
        });
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
