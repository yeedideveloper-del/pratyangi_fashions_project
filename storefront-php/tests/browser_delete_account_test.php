<?php
declare(strict_types=1);

// NEEDS MySQL (see tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_delete_account_test
// SF19: Account > Privacy > Delete my account, in headless Chrome (which suppresses window.confirm, like the live bug): an email account and a
// Google-only account (no password). Email me a code -> no code / wrong code -> a message; right code -> "Yes, delete" -> home with
// "Your account was deleted"; then the account is emptied, sessions gone, orders anonymised, one "deleted" email.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_delete_account_test: Chrome not found\n";
    exit(0);
}
$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('browser_delete_account_test');
$tmp = Tmp::dir('pf_del_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);

foreach (['email' => false, 'google-only' => true] as $kind => $googleOnly) {
    $email = 'del' . bin2hex(random_bytes(3)) . '@example.com';
    $signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Delete Check', 'email' => $email, 'password' => 'Saree2026']));
    $cookie = preg_match("/^pf_session=([^;]*);/", $signup->cookies()[0] ?? "", $m) === 1 ? $m[1] : "";
    $id = (int) $pdo->query('SELECT id FROM shop_customers WHERE email = ' . $pdo->quote($email))->fetchColumn();
    if ($googleOnly) {
        $pdo->prepare('UPDATE shop_customers SET password_hash = NULL WHERE id = ?')->execute([$id]);
        $pdo->prepare('INSERT INTO shop_customer_identities (customer_id, provider, provider_user_id) VALUES (?, ?, ?)')->execute([$id, 'google', 'g-' . $id]);
    }
    $pdo->prepare("INSERT INTO shop_orders (order_no, customer_id, idempotency_key, status, items_total_paise, total_paise, ship_name, ship_phone, ship_house, ship_street, ship_city, ship_state, ship_pincode) VALUES (?, ?, ?, 'placed', 100000, 100000, 'Delete Check', '9876543210', '12 Lane', 'MG Road', 'Hyderabad', 'Telangana', '500081')")
        ->execute(['SF19-' . $id, $id, 'sf19-' . $id]);
    @unlink($tmp . '/mail.log');
    file_put_contents($tmp . '/wrap.html', '<!doctype html><body><pre id="out">running</pre><iframe id="f" style="width:390px;height:900px"></iframe><script>
var COOKIE = ' . json_encode($cookie) . ';
var out = document.getElementById("out"), f = document.getElementById("f"), log = [];
function wait(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
function load(url) { return new Promise(function (r) { f.onload = function () { r(); }; f.src = url; }); }
function q(s) { return f.contentDocument.querySelector(s); }
function said() { var e = q("[data-pf=delete-result]"); return e && !e.hidden ? e.textContent.trim() : "(none)"; }
function enter(code) { var i = q("[data-pf=delete-code]"); if (i.value !== code) { i.value = code; i.dispatchEvent(new Event("input", { bubbles: true })); } q("[data-pf=delete-form] button[type=submit]").click(); }
(async function () {
  try {
    document.cookie = "pf_session=" + COOKIE + "; path=/";
    await load("/account/privacy"); await wait(400);
    q("[data-pf=delete-form] button[type=submit]") && (q("[data-pf=delete-form]").hidden = false);
    enter("111111"); await wait(100); enter("111111"); await wait(1200); log.push("nocode=" + said());
    q("[data-pf=delete-send]").click(); await wait(1500); log.push("sent=" + said());
    var mail = await (await fetch("/__mail")).text(), codes = mail.match(/Your code is (\\d{6})/g) || [];
    var code = codes.length ? codes[codes.length - 1].slice(-6) : "";
    var wrong = code === "000000" ? "000001" : "000000";
    enter(wrong); await wait(100); log.push("armed=" + said()); enter(wrong); await wait(1200); log.push("wrong=" + said());
    enter(code); await wait(100); enter(code); await wait(3000);
    log.push("path=" + f.contentWindow.location.pathname + f.contentWindow.location.search);
    var toast = f.contentDocument.querySelector(".pf_toast"); log.push("toast=" + (toast ? toast.textContent : "(none)"));
  } catch (e) { log.push("script error " + e); }
  out.textContent = "RESULT " + log.join(" ;; ") + " END";
})();
</script></body>');
    $server = BrowserRig::serve($router, 3000, ['PF_CC_SMS' => 'false', 'PF_CC_FWD' => '1']);
    try {
        $dom = BrowserRig::dump($chrome, $tmp . '/profile', 'http://localhost:3000/__w', 1000, 1000, 20000);
    } finally {
        BrowserRig::stop($server);
    }
    $result = preg_match('/RESULT (.*?) END/s', $dom, $m) === 1 ? $m[1] : 'no result';
    $mail = (string) @file_get_contents($tmp . '/mail.log');
    $t->test($kind . ': every step says something, success goes home with the message', function () use ($t, $result): void {
        $t->contains('nocode=Tap "Email me a code" first', $result, $result);
        $t->contains('sent=', $result, $result);
        $t->contains('armed=This cannot be undone', $result, $result);
        $t->ok(preg_match('/wrong=(?!\(none\))\S/', $result) === 1 && !str_contains($result, 'wrong=This cannot'), 'wrong code shows an error: ' . $result);
        $t->contains('path=/ ;;', $result, $result);
        $t->contains('toast=Your account was deleted', $result, $result);
    });
    $t->test($kind . ': account emptied, sessions gone, order anonymised, one deleted email', function () use ($t, $pdo, $id, $mail, $email): void {
        $c = $pdo->query('SELECT email, mobile, password_hash, name FROM shop_customers WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $t->ok($c['email'] === null && $c['password_hash'] === null && $c['name'] === 'Deleted customer', 'customer emptied');
        $t->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shop_sessions WHERE customer_id = ' . $id)->fetchColumn(), 'no session left');
        $t->same(0, (int) $pdo->query('SELECT COUNT(*) FROM shop_customer_identities WHERE customer_id = ' . $id)->fetchColumn(), 'no sign-in method left');
        $o = $pdo->query('SELECT ship_name, ship_phone, ship_street, ship_city FROM shop_orders WHERE customer_id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $t->ok($o !== false && $o['ship_name'] === 'Deleted customer' && $o['ship_phone'] === '0000000000' && $o['ship_street'] === 'Removed on request' && $o['ship_city'] === 'Hyderabad', 'order kept, name/phone/street removed');
        $t->same(1, substr_count($mail, 'To: ' . $email) - substr_count($mail, 'Your code is'), 'one email besides the codes (the deleted email): ' . substr_count($mail, 'To: '));
    });
}
exit($t->finish());
