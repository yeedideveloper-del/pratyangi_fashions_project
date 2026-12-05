<?php
declare(strict_types=1);

// EP4i: the gold wordmark in the site footer and in the emails (EP4k: light = mail-light.png, dark-mode = mail-gold.png, header + footer; site footer = footer-gold.png), and the bag's
// delivery charge: nothing sellable = Rs 0, gone lines never counted. No database; node runs the real pfShipPaise. Run: php tests/gold_logo_bag_ship_test.php
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Mail\MailTemplates;
use Pratyangi\Views\ShopInfo;

$t = new TestCase('gold_logo_bag_ship_test');
$brand = dirname(__DIR__) . '/public/assets/images/brand/';
ShopInfo::init(Helpers::config(['SHOP_SUPPORT_EMAIL' => 'info@example.com']), $brand);

$t->test('gold PNGs exist, are PNG with a transparent corner, 2x sizes', function () use ($t, $brand): void {
    foreach (['mail-gold.png' => 434, 'mail-light.png' => 1160] as $f => $w) { // EP4k: owner files, PNG, < 200 KB
        $t->ok(filesize($brand . $f) < 200 * 1024, $f . ' under 200 KB');
        $s = getimagesize($brand . $f);
        $t->same([$w, IMAGETYPE_PNG], [$s[0] ?? 0, $s[2] ?? 0], $f);
        if (function_exists('imagecreatefrompng')) {
            $t->same(127, (imagecolorat(imagecreatefrompng($brand . $f), 0, 0) >> 24) & 0x7F, $f . ' transparent');
        }
    }
});
$t->test('site footer lockup = gold wordmark; header lockup unchanged', function () use ($t): void {
    $t->contains('src="/assets/images/brand/footer-gold.png"', ShopInfo::lockup(false, true));
    $t->same([600, IMAGETYPE_PNG], array_slice(getimagesize(dirname(__DIR__) . '/public/assets/images/brand/footer-gold.png') ?: [0, 0, 0], 0, 1) + [1 => (getimagesize(dirname(__DIR__) . '/public/assets/images/brand/footer-gold.png') ?: [0, 0, 0])[2]], 'footer PNG 600 wide'); $t->ok(filesize(dirname(__DIR__) . '/public/assets/images/brand/footer-gold.png') < 200 * 1024, 'footer PNG under 200 KB');
    $t->contains('src="/assets/images/brand/logo_v42.png"', ShopInfo::lockup(true));
    $t->contains('ShopInfo::lockup(false, true)', (string) file_get_contents(dirname(__DIR__) . '/app/Views/partials/footer.php'));
});
$t->test('footer brand text stays light on /about (EP4l: .pf_about p made it #1f1f1f on #222)', function () use ($t): void {
    $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/site.css');
    $at = strpos($css, '.f_viWW_footer .f_viWW_footerBrand p { color: #dedbd4; }');
    $t->ok($at !== false && $at > (int) strpos($css, '.pf_about p {'), 'footer rule after .pf_about p');
    $t->ok(str_contains($css, '.f_viWW_footer .f_viWW_brandOf { color: #cfc9bd; }'), 'company line colour');
});
$t->test('email: light header keeps email-logo.png, dark block + footer use the gold wordmark', function () use ($t): void {
    $html = MailTemplates::layout('Order placed', ['Thank you.'])['html'];
    $t->contains('<span class="pf-light">', $html);
    $t->same(2, preg_match_all('#<span class="pf-light"><img src="[^"]*/assets/images/brand/mail-light\.png"#', $html), 'light: header + footer');
    $t->same(2, preg_match_all('#<span class="pf-dark"[^>]*><img src="[^"]*/assets/images/brand/mail-gold\.png"#', $html), 'dark: header + footer');
    $t->ok(!str_contains($html, '.svg'), 'emails: PNG only');
});
$t->test('bag: Rs 0 goods (only a gone line) = no delivery charge; sellable goods still charged; gone lines not counted', function () use ($t): void {
    $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/bag-page.js');
    preg_match('/  win\.pfShipPaise = function \(goodsPaise, qty\) \{.*?\n  \};\n/s', $js, $m);
    $t->ok(isset($m[0]), 'pfShipPaise found');
    $script = 'var cell={a:{"data-flat":"11000","data-min":"200000"},textContent:"",getAttribute:function(k){return this.a[k];}};'
        . 'var win={document:{querySelector:function(s){return s.indexOf("shipping")>=0?cell:null;}}};' . ($m[0] ?? '')
        . 'var out=[win.pfShipPaise(0,1),cell.textContent,win.pfShipPaise(50000,1),cell.textContent,win.pfShipPaise(200000,2)];console.log(JSON.stringify(out));';
    $tmp = Helpers::tempDir('pf_ship_') . '/s.js';
    file_put_contents($tmp, $script);
    $got = json_decode((string) shell_exec('node ' . escapeshellarg($tmp)), true);
    $t->same([0, 'Free', 11000, '₹110', 0], $got, '₹0 goods = 0; ₹500 = flat ₹110; ₹2,000 = free');
    $t->contains('var sellQty = items.reduce(function (n, item) { return n + view.counted(item); }, 0);', $js);
    $t->contains('sellQty > 0 ? win.pfShipPaise(view.totalPaise, sellQty)', $js);
    $t->contains("item.state === 'ok' ? item.quantity", $js, 'counted(): only ok / limited lines count (gone = 0)');
});
exit($t->finish());
