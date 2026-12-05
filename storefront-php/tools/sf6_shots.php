<?php
declare(strict_types=1);

// NEEDS MySQL (throwaway test database, see tests/lib/DbGuard.php) and Chrome. Run: tools\run_db.ps1 -Only ..\tools\sf6_shots
// SF6 screenshots into E:\Testing fashion store\.tmp\sf6\: product page at 320/390/1440 (signed out), order-placed page at 390 (signed in, DEMO_UI preview order).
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
$tmp = Tmp::dir('pf_sf6s_');
$router = BrowserRig::router($tmp);
$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], ['name' => 'Asha Rao', 'email' => 'sf6s' . bin2hex(random_bytes(3)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';

// [file name, path, widths, signed in]
$shots = [['product', '/product?sku=MOCK-SAR-001', [320, 390, 1440], false], ['home', '/', [320, 390, 1440], false], ['bag', '/bag', [320, 390, 1440], false], ['account', '/account', [320, 390, 1440], true], ['order-placed', '/account/orders/PF12341?placed=1', [390], true]];
// SF14: the address sheet, steps 1-3 (CSS opens the sheet at that step; step 1 with the code row shown). Only these run with PF_SHOTS=addr.
$sheet = static fn (int $n): string => '<style>[data-pf-address-modal]{display:flex!important}.pf_step{display:none!important}.pf_step[data-pf-step="' . $n . '"]{display:grid!important}[data-pf-otp],[data-pf-otp-resend]{display:grid!important}[data-pf-otp-wait]::before{content:"Resend in 0:30"}</style>';
$addr = [['addr-step1', '/account', [320, 390, 1440], true, $sheet(1)], ['addr-step2', '/account', [320, 390], true, $sheet(2)], ['addr-step3', '/account', [320, 390], true, $sheet(3)]];
// SF16: PF_SHOTS=sf16 = bag with one saree (floating bar), checkout (price box), address sheet step 1 (phone field)
$sf16 = [['bag-item', '/bag', [320, 390, 1440], false], ['checkout', '/checkout', [320, 390], true, '<style>[data-pf-address-modal],.FVHMJa_main,.FVHMJa_top{display:none!important}</style>'], ['addr-step1', '/account', [320, 390], true, $sheet(1)]];
$sf17 = [['account', '/account', [320, 390, 1440], true], ['search-open', '/', [320, 390, 1440], false, '', 'setTimeout(()=>{const s=q("[data-pf=search-open]");if(s)s.click();},300);']];
$shots = getenv('PF_SHOTS') === 'sf17' ? $sf17 : $shots;
// SF18/UI1: checkout (address + price box), wishlist row, product cards
$sf18 = [['checkout', '/checkout', [320, 390], true, '<style>[data-pf-address-modal]{display:none!important}</style>'], ['wishlist', '/wishlist', [320, 390], false], ['cards', '/new-arrivals', [320, 390], false]];
$shots = getenv('PF_SHOTS') === 'sf18' ? $sf18 : $shots;
// VERIFY35: checkout with 2 saved addresses (test DB): the card; Change open + price box; a product card at 390 as a touch phone (index 6 = extra Chrome args)
$after = static fn (string $js): string => '<style>[data-pf-address-modal]{display:none!important}</style><script>addEventListener("load",()=>setTimeout(()=>{' . $js . '},900));</script>';
$touch = '--blink-settings=primaryHoverType=1,availableHoverTypes=1,primaryPointerType=2,availablePointerTypes=2';
$v35 = [['co-card', '/checkout', [320, 390], true, $after('document.querySelector(".FVHMJa_addressList").scrollIntoView()')],
    ['co-change', '/checkout', [320, 390], true, $after('document.querySelector("[data-pf-change-address]").click();document.querySelector(".FVHMJa_addressList").scrollIntoView()')],
    ['co-price', '/checkout', [320, 390], true, $after('document.querySelector(".FVHMJa_prices").scrollIntoView({block:"center"})')],
    ['card-touch', '/new-arrivals', [390], false, '', 'q(".JEjkwq_card").scrollIntoView();', $touch]];
// FIX36: /account for a mobile-login customer (mobile, no email) and an email-only one (index 7 = extra customer fields)
$fix36 = [['acct-mobile', '/account', [320, 390, 1440], true, '', '', null, ['email' => '', 'name' => 'Asha Rao', 'mobile' => '+919800000130', 'mobile_verified_at' => '2026-10-03 08:05:00']],
    ['acct-email', '/account', [320, 390, 1440], true, '', '', null, ['mobile' => null]]];
$shots = getenv('PF_SHOTS') === 'fix36' ? $fix36 : $shots;
// SEO37: small gold text (home eyebrows, product stars) before/after; PF_SHOTS_TAG = before|after goes in the file name
$tag = getenv('PF_SHOTS_TAG') ?: 'x';
$seo37 = [['gold-home-' . $tag, '/', [390, 1440], false, '', 'q(".YnyroG_eyebrow").scrollIntoView({block:"center"});'], ['gold-product-' . $tag, '/product?sku=MOCK-SAR-001', [390, 1440], false, '', 'const s=q(".pf_stars");if(s)s.scrollIntoView({block:"center"});']];
$shots = getenv('PF_SHOTS') === 'seo37' ? $seo37 : $shots;
$shots = getenv('PF_SHOTS') === 'pol1' ? array_map(static fn (string $p): array => ['pol2' . str_replace('/', '-', $p), $p, [320, 390, 1440], false, ''], ['/privacy', '/terms', '/shipping-policy', '/cancellation-policy', '/refund-policy', '/exchange-policy', '/cookie-policy', '/payment-policy', '/disclaimer', '/contact']) : $shots;
// SF19: login + signup (Google note; a local stand-in button), cards, quick view, checkout saved address, account privacy
$sf19 = [['login', '/login', [320, 390, 1440], false], ['signup', '/signup', [320, 390, 1440], false], ['cards', '/new-arrivals', [320, 390, 1440], false, '', 'q(".JEjkwq_card").scrollIntoView();'],
    ['quickview', '/new-arrivals', [320, 390, 1440], false, '', 'q("[data-pf=quick-view]").click();'], ['co-address', '/checkout', [320, 390, 1440], true, $after('document.querySelector(".FVHMJa_addressList").scrollIntoView()')],
    ['privacy', '/account/privacy', [320, 390, 1440], true]];
// SF19-7: the address form at 390, gift off (account mobile pre-filled + note, Verify) and gift on (receiver labels, empty number)
$open7 = 'const g=q("#addr-gift");g.dispatchEvent(new Event("change"));';
$addr7 = [['addr-gift-off', '/account/addresses', [390], true, '<style>[data-pf-address-modal]{display:flex!important}</style>', $open7, null, ['mobile' => '+919800000130', 'mobile_verified_at' => null]], ['addr-gift-on', '/account/addresses', [390], true, '<style>[data-pf-address-modal]{display:flex!important}</style>', 'q("#addr-gift").click();', null, ['mobile' => '+919800000130', 'mobile_verified_at' => null]]];
$shots = getenv('PF_SHOTS') === 'addr7' ? $addr7 : $shots;
$custId = 7;
$pdoFactory = null;
if (in_array(getenv('PF_SHOTS'), ['verify35', 'sf19'], true)) {
    $shots = getenv('PF_SHOTS') === 'sf19' ? $sf19 : $v35;
    $seedPdo = DbGuard::connect();
    DbGuard::clean($seedPdo);
    $seedPdo->prepare('INSERT INTO shop_customers (name, email, password_hash, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, NOW(3), NOW(3), NOW(3))')->execute(['Asha Rao', 'asha@example.com', 'x']);
    $custId = (int) $seedPdo->lastInsertId();
    $repo = new \Pratyangi\Address\AddressRepo($seedPdo);
    foreach ([['Home', 'Asha Rao', 'Flat 4B, Lotus Residency', true], ['Work', 'Asha Rao', 'Plot 12, Hitech City Road', false]] as [$type, $nm, $house, $def]) {
        $repo->create($custId, ['type' => $type, 'label' => '', 'recipient_name' => $nm, 'phone' => '9876543210', 'alternate_phone' => null, 'house' => $house, 'street' => 'Madhapur', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081', 'is_default' => $def ? 1 : 0, 'isDefault' => $def]);
    }
    $pdoFactory = static fn (): \PDO => $seedPdo;
    $seed = 'localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"MOCK-SAR-001",quantity:1}]));';
}
$shots = getenv('PF_SHOTS') === 'addr' ? $addr : (getenv('PF_SHOTS') === 'sf16' ? $sf16 : $shots);
$seed = in_array(getenv('PF_SHOTS'), ['verify35', 'sf19'], true) ? $seed : (getenv('PF_SHOTS') === 'sf18' ?'localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"MOCK-SAR-001",quantity:1}]));localStorage.setItem("pratyangi-demo-wishlist",JSON.stringify(["MOCK-SAR-001","MOCK-SAR-002"]));' : (getenv('PF_SHOTS') === 'sf16' ?'localStorage.setItem("pratyangi-demo-bag",JSON.stringify([{id:"MOCK-SAR-001",quantity:1}]));' : '')); // a fresh visit is otherwise an empty bag
$port = 8436;
foreach ([false, true] as $signedIn) {
    if (getenv('PF_SHOTS') === 'sf19') { // a local stand-in for Google's button (never the real script)
        file_put_contents($tmp . '/gsi.js', 'window.google={accounts:{id:{initialize:function(){},renderButton:function(el,o){el.innerHTML=\'<div style="height:40px;width:\'+(o.width||300)+\'px;max-width:100%;margin:auto;border:1px solid #dadce0;border-radius:4px;display:grid;place-items:center;font:500 14px Arial;color:#3c4043;background:#fff">Continue with Google</div>\';}}}};');
    }
    $server = BrowserRig::serve($router, $port, ['PF_CC_COOKIE' => $cookie, 'PF_CC_ALL' => $signedIn ? '1' : '0', 'PF_TEST_DEMO_UI' => 'true'] + (getenv('PF_SHOTS') === 'sf19' ? ['PF_CC_GCLIENT' => 'shots.apps.googleusercontent.com', 'PF_CC_GSCRIPT' => '/__gsi.js'] : []));
    try {
        foreach ($shots as $shot) {
            [$name, $path, $widths, $needsIn] = $shot;
            $css = $shot[4] ?? '';
            if ($needsIn !== $signedIn) {
                continue;
            }
            foreach ($widths as $width) {
                $height = $width >= 768 ? 1100 : 844;
                // account pages refuse framing and come up blank headless: render them here (same app, DEMO_UI preview order) and serve that HTML as /__w
                $demo = Helpers::app(Helpers::config(['DEMO_UI' => 'true'] + ($css !== '' && $pdoFactory === null ? ['SMS_ENABLED' => 'true', 'SMS_MODE' => 'log', 'SMS_LOG_PATH' => $tmp . '/sms.log'] : [])), null, null, null, null, $pdoFactory);
                $page = (new ReflectionProperty($demo, 'shopPages'))->getValue($demo); // like orders_pages_test: a fixed signed-in customer
                (new ReflectionProperty($page, 'sessionLookup'))->setValue($page, static fn (string $token): ?array => ($shot[7] ?? []) + ['id' => $custId, 'name' => 'Asha Rao', 'email' => 'asha@example.com', 'created_at' => '2026-10-03 08:00:00', 'email_verified_at' => '2026-10-03 08:05:00']);
                $res = $needsIn ? $demo->handle(Helpers::request('GET', $path, ['Cookie' => 'pf_session=abc'])) : null;
                $needsIn ? file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0;background:#888"><script>localStorage.clear();' . $seed . '</script><iframe width="' . $width . '" height="' . $height . '" style="border:0;display:block" srcdoc="' . htmlspecialchars(preg_replace('/<head>/', '<head><base href="http://127.0.0.1:' . $port . '/">', str_replace('</head>', $css . '</head>', $res->body()), 1), ENT_QUOTES) . '"></iframe>') : file_put_contents($tmp . '/wrap.html', '<!doctype html><body style="margin:0;background:#888"><script>localStorage.clear();' . $seed . '</script><style>html{overflow:hidden}</style><iframe id="f" src="' . $path . '" width="' . $width . '" height="' . $height . '" style="border:0;display:block"></iframe><script>'
                    . 'const q=s=>document.getElementById("f").contentDocument.querySelector(s);document.getElementById("f").onload=()=>setTimeout(()=>{const a=q("[data-pf=cookie-accept]");if(a)a.click();' . ($shot[5] ?? '') . '},1200);</script>');
                $file = $out . '/' . $name . '-' . $width . '.png';
                $p = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--user-data-dir=' . Tmp::profile(), '--virtual-time-budget=8000', ...(($shot[6] ?? null) !== null ? [$shot[6]] : []), '--window-size=' . max($width + 20, 500) . ',' . ($height + 20),
                    '--screenshot=' . $file, 'http://127.0.0.1:' . $port . '/__w'], [['null'], ['pipe', 'w'], ['pipe', 'w']], $pipes); // account pages refuse framing: open them directly
                Tmp::track($p);
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                Tmp::kill($p);
                echo $file . "\n";
            }
        }
    } finally {
        BrowserRig::stop($server);
    }
}
