<?php
declare(strict_types=1);

// DEV ONLY (tests\ is never packed into a zip). Runs the real shop with a FAKE Razorpay so a local order can be "paid" without money:
//   php -d extension=gd -S 127.0.0.1:8101 -t public tests\dev_fakepay_router.php     (tools\start_dev.ps1 must already run MySQL 3399 + the scratch ERP 8095)
// Settings = config.dev.php (made by start_dev.ps1) + PAYMENTS/CHECKOUT on, fake Razorpay keys, mail to a log file, and the seller block of config.live.example.php.
// The page gets /__fakepay.js: a stand-in window.Razorpay whose open() "pays" at once (POST /__fakepay/pay) and calls the shop's own handler.
$root = dirname(__DIR__);
$tmp = dirname($root, 2) . '/.tmp/demo';
is_dir($tmp) || mkdir($tmp, 0775, true);
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($path !== '/' && is_file($root . '/public' . $path)) {
    return false; // static files as php -S serves them
}
require $root . '/app/bootstrap.php';
require __DIR__ . '/lib/DevFakeRazorpay.php';
$store = $tmp . '/fakepay.json';

if ($path === '/__fakepay.js') {
    header('Content-Type: text/javascript; charset=utf-8');
    echo "/* DEV fake Razorpay */ window.Razorpay = function (o) { this.o = o; this.ev = {}; };\n"
        . "window.Razorpay.prototype.on = function (n, f) { this.ev[n] = f; };\n"
        . "window.Razorpay.prototype.open = function () { var o = this.o; fetch('/__fakepay/pay', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ order_id: o.order_id }) })"
        . ".then(function (r) { return r.json(); }).then(function (p) { o.handler({ razorpay_order_id: o.order_id, razorpay_payment_id: p.payment_id, razorpay_signature: p.signature }); }); };\n";
    return true;
}
if ($path === '/__fakepay/pay' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $in = json_decode((string) file_get_contents('php://input'), true);
    $rzp = new DevFakeRazorpay($store);
    $pay = $rzp->pay((string) ($in['order_id'] ?? ''));
    header('Content-Type: application/json');
    echo json_encode(['payment_id' => $pay, 'signature' => hash_hmac('sha256', ($in['order_id'] ?? '') . '|' . $pay, DevFakeRazorpay::SECRET)]);
    return true;
}

if ($path === '/__wrap') { // screenshots: sign in as the demo customer in this browser, fill the bag, then show the page at a set width
    $w = (int) ($_GET['w'] ?? 1440); $h = (int) ($_GET['h'] ?? 3000);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><body style="margin:0"><script src="/__wrap.js?p=' . rawurlencode((string) ($_GET['p'] ?? '/')) . '&w=' . $w . '&h=' . $h . '&do=' . rawurlencode((string) ($_GET['do'] ?? '')) . '"></script></body>';
    return true;
}
if ($path === '/__wrap.js') {
    header('Content-Type: text/javascript');
    echo 'fetch("/api/v1/auth/login",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({email:"demo.customer@example.com",password:"DemoSaree2026"})}).then(function(){localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"DEMO-001",quantity:1},{id:"DEMO-004",quantity:1}]));var f=document.createElement("iframe");f.style.cssText="border:0;display:block;width:' . (int) ($_GET['w'] ?? 1440) . 'px;height:' . (int) ($_GET['h'] ?? 3000) . 'px";f.src=' . json_encode((string) ($_GET['p'] ?? '/')) . ';f.onload=function(){setTimeout(function(){var d=f.contentDocument,q=function(s){return d.querySelector(s);};var a=' . json_encode((string) ($_GET['do'] ?? '')) . ';if(a==="address3"){q("[data-pf-open-address]").click();setTimeout(function(){d.querySelectorAll(".pf_step").forEach(function(x){x.hidden=x.getAttribute("data-pf-step")!=="3";});var pn=q(".mdI9xa_formPane");pn.scrollTop=pn.scrollHeight;var dg=q(".mdI9xa_dialog");dg.scrollTop=dg.scrollHeight;},500);}if(a==="coupon"){var c=q("[data-pf=coupon-code]");c.value="WELCOME10";var fm=q("[data-pf=coupon-form]");fm.requestSubmit?fm.requestSubmit():fm.dispatchEvent(new Event("submit",{cancelable:true}));}if(a==="confirm"){f.contentWindow.PratyangiConfirming();}if(a==="logout"){q("[data-pf=logout]").click();}if(a==="photo"){q(".P71-SG_profile [data-pf=photo-open]")?q(".P71-SG_profile [data-pf=photo-open]").click():q("[data-pf=photo-open]").click();}},900);};document.body.appendChild(f);});';
    return true;
}
$cfgFile = $tmp . '/config.fakepay.php';
if (!is_file($cfgFile) || filemtime($cfgFile) < filemtime($root . '/config.dev.php')) {
    $live = require $root . '/config.live.example.php'; // only the public seller block is taken from it
    $over = ['PAYMENTS_ENABLED' => 'true', 'CHECKOUT_ENABLED' => 'true', 'RAZORPAY_KEY_ID' => 'rzp_test_DevFake01', 'RAZORPAY_KEY_SECRET' => DevFakeRazorpay::SECRET,
        'MAIL_MODE' => 'log', 'MAIL_LOG_PATH' => $tmp . '/mail.log', 'WEB_ORIGIN' => 'http://127.0.0.1:8101,http://localhost:8101'];
    foreach (['SHOP_LEGAL_NAME', 'SHOP_ADDRESS', 'SHOP_GSTIN', 'SHOP_CIN', 'SHOP_PHONE', 'SHOP_SUPPORT_EMAIL'] as $k) {
        if (isset($live[$k])) {
            $over[$k] = $live[$k];
        }
    }
    file_put_contents($cfgFile, "<?php\nreturn array_merge(require " . var_export($root . '/config.dev.php', true) . ', ' . var_export($over, true) . ");\n");
}
putenv('PF_CONFIG=' . $cfgFile);
$_ENV['PF_CONFIG'] = $cfgFile;
$app = Pratyangi\App::create(Pratyangi\Config::load());
$prop = new ReflectionProperty(Pratyangi\App::class, 'razorpay');
$prop->setValue($app, new DevFakeRazorpay($store)); // the only change from the real shop
$request = Pratyangi\Http\Request::fromGlobals();
ob_start();
$app->handle($request)->send($request->method);
$out = (string) ob_get_clean();
if (str_contains($out, '</body>')) {
    header_remove('Content-Length');
    $out = str_replace('</body>', '<script src="/__fakepay.js"></script></body>', $out);
}
echo $out;
return true;
