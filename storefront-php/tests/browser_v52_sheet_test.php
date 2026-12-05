<?php
declare(strict_types=1);

// NEEDS MySQL (tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_v52_sheet_test
// v52 P0 bug 2: /checkout with no saved address opened the address sheet twice (two auto-opens) = the scroll lock taken twice,
// one close released one: the page stayed position:fixed (frozen). At 360 + 390, after every close path (X, Back/Cancel, Esc,
// browser Back, outside tap, save error then X, save success) and the menu: body not fixed, html not pf_locked, sheet hidden,
// the page scrolls and the button under a tap is the real button. Pincode box (product page, courier off): good / bad / empty, Enter + button.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_v52_sheet_test: Chrome not found\n";
    exit(0);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('browser_v52_sheet_test');
$tmp = Tmp::dir('pf_v52s_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$port = 3000; // the one origin the test config allows (Helpers::ORIGIN)

$walk = <<<'JS'
var f = document.getElementById("f"), log = [];
function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
function load(url) { return new Promise(function (r) { f.onload = function () { f.onload = null; setTimeout(r, 1000); }; f.src = url; }); }
function reloaded() { return new Promise(function (r) { f.onload = function () { f.onload = null; setTimeout(r, 1000); }; }); }
function d() { return f.contentDocument; }
function q(s) { return d().querySelector(s); }
function fill(k, v) { var el = q("[data-pf-field=" + k + "]"); el.value = v; el.dispatchEvent(new Event("input", { bubbles: true })); el.dispatchEvent(new Event("change", { bubbles: true })); }
function post(u, b) { return fetch(u, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(b) }).then(function (r) { return r.status; }); }
// free = the page is usable: not pinned, not locked, sheet gone, it scrolls, and a tap on the probe button reaches it
async function free(name, probeSel) {
  await wait(700);
  var w = f.contentWindow, b = d().body, m = q("[data-pf-address-modal]"), probe = q(probeSel);
  w.scrollTo(0, 0); w.scrollTo(0, 300); var scrolled = w.scrollY > 0; w.scrollTo(0, 0);
  var hit = "noprobe";
  if (probe) { probe.scrollIntoView({ block: "center" }); var r = probe.getBoundingClientRect(), el = d().elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); hit = el && (el === probe || probe.contains(el)) ? "yes" : "no(" + (el ? el.className || el.tagName : "null") + ")"; w.scrollTo(0, 0); }
  log.push(name + ": fixed=" + (b.style.position || "-") + " locked=" + d().documentElement.classList.contains("pf_locked") + " sheet=" + (m && !m.hidden ? "open" : "hidden") + " scrolls=" + scrolled + " tap=" + hit);
}
async function openSheet() { q("[data-pf-open-address]").click(); await wait(600); }
(async function () {
  try {
    document.cookie = "pf_session=" + COOKIE + "; path=/";
    localStorage.setItem("pratyangi-demo-bag", JSON.stringify([{ id: "MOCK-SAR-001", quantity: 1 }]));
    await post("/api/v1/numbers/otp/request", { phone: N, check: true });
    var codes = (await (await fetch("/__sms")).text()).match(/\b\d{6}\b/g) || [];
    await post("/api/v1/numbers/otp/verify", { phone: N, code: codes.length ? codes[codes.length - 1] : "000000" });
    await load("/checkout");
    var m = q("[data-pf-address-modal]");
    log.push("autoOpen=" + (m && !m.hidden ? "yes" : "no"));
    var probe = "[data-pf-open-address]";
    q("[data-pf-modal-close]").click(); await free("x", probe);
    await openSheet(); q("[data-pf-step-back]").click(); await free("cancel", probe);
    await openSheet(); d().dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true })); await free("esc", probe);
    await openSheet(); f.contentWindow.history.back(); await wait(400); await free("browserBack", probe);
    await openSheet(); m.dispatchEvent(new MouseEvent("click", { bubbles: true })); await free("outside", probe);
    // the race: close, then reopen before the 220 ms close animation ends -> the new sheet stays open (step 1), one X frees the page
    await openSheet(); q("[data-pf-modal-close]").click(); await wait(80); q("[data-pf-open-address]").click(); await wait(600);
    log.push("reopen: sheet=" + (m.hidden ? "hidden" : "open") + " step=" + q("[data-pf-step-no]").textContent);
    q("[data-pf-modal-close]").click(); await free("quickReopen", probe);
    // save error: the server refuses (stubbed 422) -> sheet stays open with the message; then X releases the page
    await openSheet();
    var realFetch = f.contentWindow.fetch;
    f.contentWindow.fetch = function (u, o) { return String(u).indexOf("/api/v1/addresses") === 0 && o && o.method === "POST" ? Promise.resolve(new Response(JSON.stringify({ errors: { house: "Enter the house, flat or building." } }), { status: 422, headers: { "Content-Type": "application/json" } })) : realFetch.apply(this, arguments); };
    fill("name", "New Buyer"); fill("phone", N); q("[data-pf-verify]").click(); await wait(1200);
    q("[data-pf-step-next]").click(); await wait(300);
    fill("pincode", "500081"); fill("city", "Hyderabad"); fill("state", "Telangana"); q("[data-pf-step-next]").click(); await wait(300);
    fill("house", "123456"); fill("street", "Hyd"); q("[data-pf-modal-save]").click(); await wait(800);
    var he = q("[data-pf-error=house]");
    log.push("saveError: msg=" + (he && !he.hidden ? he.textContent : "none") + " step=" + q("[data-pf-step-no]").textContent);
    f.contentWindow.fetch = realFetch;
    q("[data-pf-modal-close]").click(); await free("afterError", probe);
    // save success
    await openSheet();
    fill("name", "New Buyer"); fill("phone", N); q("[data-pf-verify]").click(); await wait(1200);
    q("[data-pf-step-next]").click(); await wait(300);
    fill("pincode", "500081"); fill("city", "Hyderabad"); fill("state", "Telangana"); q("[data-pf-step-next]").click(); await wait(300);
    fill("house", "123456"); fill("street", "Hyd");
    var l = reloaded(); q("[data-pf-modal-save]").click(); await Promise.race([l, wait(6000)]);
    await free("saved", "[data-pf-continue]");
    // the menu (phone header)
    var tg = q("[data-pf=shop-toggle]");
    if (tg && tg.checkVisibility()) { tg.click(); await wait(500); tg.click(); await free("menu", "[data-pf-continue]"); } else log.push("menu: none");
    // pincode box (product page; courier off here = "Ships across India"); Enter = form submit, and the button
    await load("/product?sku=MOCK-SAR-001");
    var pin = q("#pf-pin"), btn = q("[data-pf=pincode] button[type=submit]"), err = q("[data-pf=pincode-error]"), card = q("[data-pf=pincode-result] b");
    function pinState() { return (err.hidden ? "" : "err:" + err.textContent) + "|" + card.textContent; }
    pin.value = ""; btn.click(); await wait(300); log.push("pinEmpty=" + pinState());
    pin.value = "12"; pin.form.requestSubmit(); await wait(300); log.push("pinBad=" + pinState());
    pin.value = "500081"; pin.form.requestSubmit(); await wait(800); log.push("pinGood=" + pinState());
  } catch (e) { log.push("ERROR " + e); }
  var out = document.createElement("pre"); out.textContent = "@@" + JSON.stringify(log) + "@@"; document.body.appendChild(out);
})();
JS;

$server = BrowserRig::serve($router, $port, ['PF_CC_SMS' => 'true', 'PF_CC_FWD' => '1', 'PF_CC_PAY' => '1', 'PF_CC_ALL' => '1', 'PF_CC_SMSLOG' => '1']);
try {
    foreach ([360, 390] as $w) {
        $signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'New Buyer', 'email' => 'v52s_' . $w . bin2hex(random_bytes(2)) . '@example.com', 'password' => 'Saree2026']));
        $cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? $m[1] : '';
        $number = '9' . substr((string) random_int(100000000, 999999999), 0, 9);
        file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $w . 'px;height:780px;border:0"></iframe><script>var COOKIE=' . json_encode($cookie) . ',N=' . json_encode($number) . ';' . $walk . '</script></body>');
        $dom = BrowserRig::dump($chrome, $tmp . '/p', 'http://localhost:' . $port . '/__w', $w + 20, 820, 40000);
        $log = preg_match('/@@(\[.*\])@@/s', html_entity_decode($dom, ENT_QUOTES), $mm) === 1 ? (json_decode($mm[1], true) ?: []) : ['no answer from Chrome'];
        $all = implode(' ;; ', $log);
        echo "  @{$w}: {$all}\n";
        $t->test("@{$w}: no address -> the sheet opens once; every close path leaves the page free", function () use ($t, $all): void {
            $t->ok(!str_contains($all, 'ERROR') && !str_contains($all, 'no answer'), $all);
            $t->contains('autoOpen=yes', $all, $all);
            foreach (['x', 'cancel', 'esc', 'browserBack', 'outside', 'quickReopen', 'afterError'] as $p) {
                $t->contains($p . ': fixed=- locked=false sheet=hidden scrolls=true tap=yes', $all, $p . ': ' . $all);
            }
            $t->contains('reopen: sheet=open step=1', $all, $all);
            $t->contains('saveError: msg=Enter the house, flat or building. step=3', $all, $all);
            $t->contains('saved: fixed=- locked=false sheet=hidden scrolls=true tap=yes', $all, $all);
            $t->ok(str_contains($all, 'menu: fixed=- locked=false') || str_contains($all, 'menu: none'), 'menu ' . $all);
        });
        $t->test("@{$w}: pincode empty / bad / good give a clear message, no stuck 'Checking'", function () use ($t, $all): void {
            $t->contains('pinEmpty=err:Enter a 6-digit pincode.', $all, $all);
            $t->contains('pinBad=err:Enter a 6-digit pincode.', $all, $all);
            $t->contains('pinGood=|Ships across India', $all, $all);
        });
    }
} finally {
    BrowserRig::stop($server);
}
exit($t->finish());
