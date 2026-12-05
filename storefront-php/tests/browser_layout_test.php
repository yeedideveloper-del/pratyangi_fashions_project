<?php
declare(strict_types=1);

// NEEDS MySQL (see tests/lib/DbGuard.php) and Google Chrome. Run: tools\run_db.ps1 -Only browser_layout_test
// Every page at 320 360 390 414 768 1024 1440 px, signed out and signed in (one Chrome per width, all pages in turn inside an iframe of that
// width, because headless Chrome will not make a window narrower than ~500px). FAILS on: page wider than the viewport, an element sticking
// out of it (unless a scrolling/clipping parent holds it), a tap target under 44px (inline links inside a sentence are exempt).
// The full list goes to .claude/snapshots/m1/layout-failures.txt; the output groups it by kind and selector.
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';
require __DIR__ . '/lib/DbGuard.php';
require __DIR__ . '/lib/BrowserRig.php';

use Pratyangi\Http\DbRateLimitStore;
use Pratyangi\Mail\LogMailer;

$chrome = BrowserRig::chrome();
if ($chrome === null) {
    echo "SKIP browser_layout_test: Chrome not found\n";
    exit(0);
}
$widths = [320, 360, 390, 414, 768, 1024, 1440];
$sku = 'MOCK-SAR-001';
// [name, url, optional JS run in the page (w = its window) before measuring]
$pages = [
    ['home', '/', ''],
    ['menu-open', '/', 'w.document.querySelector("[data-pf=shop-toggle]").click()'],
    ['search-open', '/', 'w.document.querySelector("[data-pf=search-open]").click()'],
    ['new-arrivals', '/new-arrivals', ''],
    ['quick-view', '/new-arrivals', 'w.document.querySelector("[data-pf=quick-view]").click()'],
    ['collection', '/collection/sarees', ''],
    ['search', '/search?q=saree', ''],
    ['product', '/product?sku=' . $sku, ''],
    ['bag', '/bag', ''],
    ['checkout', '/checkout', ''],
    ['about', '/about', ''], // P4
    ['review', '/checkout/review', ''], // P2: needs the address made below (signed in); signed out = the sign-in page
    ['wishlist', '/wishlist', ''],
    ['login', '/login', ''],
    ['signup', '/signup', ''],
    ['forgot', '/forgot-password', ''],
    ['help-account', '/account-help', ''],
    ['account', '/account', ''],
    ['account-orders', '/account/orders', ''],
    ['account-addresses', '/account/addresses', ''],
    ['account-notifications', '/account/notifications', ''],
    ['account-payments', '/account/payments', ''],
    ['account-membership', '/account/membership', ''], // P5: Coming soon page
    ['account-privacy', '/account/privacy', ''],
    ['account-reviews', '/account/reviews', ''],
    ['account-help', '/account/help', ''],
    // UI8-F/G: the open photo dialog (scrolls inside itself when the screen is short) and Help with every FAQ answer open
    ['address-dialog-checkout', '/checkout', 'const b=w.document.querySelector("[data-pf-open-address]");if(b)b.click()'], // P6: dialogs open
    ['address-dialog-account', '/account/addresses', 'const b=w.document.querySelector("[data-pf-open-address]");if(b)b.click()'],
    ['logout-dialog', '/account', 'const b=w.document.querySelector(".pnvDaq_logout,[data-pf=logout]");if(b)b.click()'],
    ['photo-dialog', '/account', 'const b=w.document.querySelector("[data-pf=photo-open]");if(b)b.click()'],
    ['account-help-faq', '/account/help', 'w.document.querySelectorAll(".pf_helpFaq details").forEach(d=>{d.removeAttribute("name");d.open=true})'],
    ['privacy', '/privacy', ''],
    ['terms', '/terms', ''],
    ['refund-policy', '/refund-policy', ''],
    ['shipping-policy', '/shipping-policy', ''],
    ['contact', '/contact', ''],
    ['cancellation-policy', '/cancellation-policy', ''],
    ['exchange-policy', '/exchange-policy', ''],
    ['contact-grievance', '/contact#grievance', ''],
    ['error-404', '/no-such-page', ''],
    ['error-403', '/__e/403', ''],
    ['error-429', '/__e/429', ''],
    ['error-500', '/__e/500', ''],
    ['error-503', '/__e/503', ''],
    // UI-EMPTY: pages named *-empty load with no demo bag / wishlist; every empty state is measured on every page (measure() below)
    ['wishlist-empty', '/wishlist', ''],
    ['bag-empty', '/bag', ''],
    ['search-none', '/search?q=zzqxnothing', ''],
    ['collection-none', '/new-arrivals?q=zzqxnothing', ''],
];
if (($onlyPages = getenv('PF_LAYOUT_PAGES')) !== false && $onlyPages !== '') { // shortcut: a quick re-run of a few pages while fixing; the full run ignores it
    $pages = array_values(array_filter($pages, static fn (array $p): bool => in_array($p[0], explode(',', $onlyPages), true)));
}
if (getenv('PF_TEST_DEMO_UI') === 'true') { // the preview screens (UI6)
    // UI7b: the mock orders (every status), cancel / return, the preview receipt; /checkout/demo-confirmation only redirects to the order-placed page
    foreach (['checkout/address', 'checkout/payment', 'checkout/review', 'account/membership', 'account/reviews', 'account/reviews/edit?id=1', 'account/orders/PF12341?placed=1', 'account/orders/PF12343', 'account/orders/PF12346', 'account/orders/PF12341/cancel', 'account/orders/PF12345/return?reason=Damaged+or+defective', 'i?demo-PF12345'] as $demoPath) {
        $pages[] = ['demo-' . str_replace(['/', '?', '='], '-', $demoPath), '/' . $demoPath, ''];
    }
}

$pdo = DbGuard::connect();
DbGuard::clean($pdo);
$t = new TestCase('browser_layout_test');
$tmp = Tmp::dir('pf_layout_');
$router = BrowserRig::router($tmp);

$clock = new FixedClock((float) time());
$setup = Helpers::app(Helpers::config(['MAIL_LOG_PATH' => $tmp . '/setup.log', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, new LogMailer($tmp . '/setup.log', $clock), static fn (): \PDO => $pdo);
$signup = $setup->handle(Helpers::request('POST', '/api/v1/auth/signup', ['Origin' => Helpers::ORIGIN], Helpers::CONSENT + ['name' => 'Layout Check', 'email' => 'layout' . bin2hex(random_bytes(3)) . '@example.com', 'password' => 'Saree2026']));
$cookie = preg_match('/^pf_session=([^;]*);/', $signup->cookies()[0] ?? '', $m) === 1 ? rawurldecode($m[1]) : '';
$t->same(201, $signup->status(), 'test account');
// P2: one address so /checkout/review draws (SMS off for this setup call only: no code needed)
$noSms = Helpers::app(Helpers::config(['SMS_ENABLED' => 'false', 'OTP_PEPPER' => str_repeat('S', 48)]), $clock, new DbRateLimitStore(static fn (): \PDO => $pdo), null, null, static fn (): \PDO => $pdo);
$t->same(201, $noSms->handle(Helpers::request('POST', '/api/v1/addresses', ['Origin' => Helpers::ORIGIN, 'Cookie' => 'pf_session=' . rawurlencode($cookie)], ['label' => '', 'name' => 'Layout Check', 'phone' => '9876543210', 'alternatePhone' => '', 'house' => '1-2-3', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081', 'isDefault' => true]))->status(), 'test address');
// P3: one REAL paid order (OrderRepo, as checkout writes it) so My Orders, the order detail and the order-placed page draw real data, not preview orders
$custId = (int) $pdo->query("SELECT id FROM shop_customers ORDER BY id DESC LIMIT 1")->fetchColumn();
$orderRepo = new \Pratyangi\Orders\OrderRepo($pdo, $clock);
$realNo = 'PF-LAYOUT' . strtoupper(bin2hex(random_bytes(3)));
$realId = $orderRepo->create(['orderNo' => $realNo, 'customerId' => $custId, 'key' => bin2hex(random_bytes(16)), 'itemsTotalPaise' => 1399800, 'taxPaise' => 66657, 'totalPaise' => 1399800,
    'shipTo' => ['name' => 'Layout Check', 'phone' => '9876543210', 'house' => '1-2-3', 'street' => 'Madhapur Main Road', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500081'],
    'items' => [['sku' => 'MOCK-SAR-001', 'name' => 'Kanjivaram Silk Saree', 'quantity' => 1, 'unitPricePaise' => 1149900, 'taxPaise' => 54757], ['sku' => 'MOCK-SAR-002', 'name' => 'Cotton Handloom Saree', 'quantity' => 1, 'unitPricePaise' => 249900, 'taxPaise' => 11900]]])['order']->id;
$rzpId = 'order_layout' . bin2hex(random_bytes(4));
$orderRepo->setRazorpayOrder($realId, $rzpId, 'test');
$t->ok($orderRepo->markPaid($realId, $rzpId, 'pay_layout' . bin2hex(random_bytes(4)), 1399800), 'real test order ' . $realNo . ' paid');
$receiptHref = \Pratyangi\Orders\OrderCard::fromStored($orderRepo->findById($realId), hash_hmac('sha256', 'receipt-links', str_repeat('S', 48)))['receipt']; // P5: the payment receipt page (same key as the test router)
foreach ([['order-detail', '/account/orders/' . $realNo], ['order-success', '/account/orders/' . $realNo . '?placed=1'], ['receipt', $receiptHref]] as [$pn, $pp]) {
    if (($onlyPages = getenv('PF_LAYOUT_PAGES')) === false || $onlyPages === '' || in_array($pn, explode(',', $onlyPages), true)) {
        $pages[] = [$pn, $pp, ''];
    }
}

// the page that walks through $pages inside an iframe and prints the findings as JSON between two markers
$js = <<<'JS'
const sleep = ms => new Promise(r => setTimeout(r, ms));
// deterministic measuring: fonts ready and no finite animation running (a cross-document view transition, a dialog fading in).
// During a view transition hit tests land on <html>, which once showed up as tap findings "hit html" on the Quick View page (FONTS1).
async function settle(w) {
  try { await Promise.race([w.document.fonts.ready, sleep(3000)]); } catch (e) { /* no fonts API: measure anyway */ }
  for (let i = 0; i < 60; i++) {
    const busy = w.document.getAnimations({ subtree: true }).some(a => a.playState === 'running' && a.effect && Number.isFinite(a.effect.getComputedTiming().endTime));
    if (!busy) return;
    await sleep(50);
  }
}
const sel = el => { let s = el.tagName.toLowerCase(); if (el.id) s += '#' + el.id; const c = (typeof el.className === 'string' ? el.className : '').trim().split(/\s+/).filter(Boolean).slice(0, 2); return c.length ? s + '.' + c.join('.') : (el.parentElement ? sel(el.parentElement) + '>' : '') + s; };
const TAP = 'a[href],button,[role=tab],[role=button],summary,select,textarea,input:not([type=hidden])';
// a small control passes when the 44x44 square around its centre hits it (or its ::after, or its label) and nothing else: an invisible tap area
function owns44(el) {
  const w = el.ownerDocument.defaultView, d = w.document, lab = el.matches('input[type=checkbox],input[type=radio]') ? el.closest('label') : null;
  el.scrollIntoView({ block: 'center', inline: 'nearest' });
  const r = el.getBoundingClientRect(), cx = r.left + r.width / 2, cy = r.top + r.height / 2;
  const top = d.elementFromPoint(cx, cy);
  if (top && !(top === el || el.contains(top) || (lab && lab.contains(top)))) return null; // its centre is under something else (an open menu or dialog): not reachable now, so not a target
  for (const dx of [-21, 0, 21]) for (const dy of [-21, 0, 21]) {
    const x = cx + dx, y = cy + dy;
    if (x < 0 || y < 0 || x >= w.innerWidth || y >= w.innerHeight) continue;
    const hit = d.elementFromPoint(x, y);
    if (hit && hit.closest('[class*="scrim"],[class*="ackdrop"],[role=dialog],.pSCCwa_menuPanel,.pf_cookie') && !el.closest('[class*="scrim"],[class*="ackdrop"],[role=dialog],.pSCCwa_menuPanel,.pf_cookie')) return null; // behind an open overlay (the page is pinned while it is open): not reachable now
    if (!hit || !(hit === el || el.contains(hit) || (lab && lab.contains(hit)))) return 'hit ' + (hit ? sel(hit) : 'nothing') + ' at ' + dx + ',' + dy;
  }
  return null;
}
function measure(w) {
  const d = w.document, W = w.innerWidth, out = [], outside = new Set();
  if (d.documentElement.scrollWidth > W) out.push(['scroll', 'html', d.documentElement.scrollWidth + '>' + W]);
  // UI8-F: a hidden header or main (opacity 0 / display none, on it or a parent) is a finding; the checks below skip hidden elements, so a blank page once passed
  for (const s of ['header', 'main']) { const el = d.querySelector(s); if (el && !el.checkVisibility({ checkVisibilityCSS: true, opacityProperty: true })) out.push(['hidden', s, 'not visible']); }
  // UI9: footer headings never overlap the first line under them, and the company details (address, CIN, ...) are visible at once
  for (const h of d.querySelectorAll('.f_viWW_footerColumn h3')) { const n = h.nextElementSibling; if (n && n.getBoundingClientRect().top < h.getBoundingClientRect().bottom - 0.5) out.push(['overlap', 'footer h3 ' + h.textContent.trim().slice(0, 20), 'covers ' + (n.textContent || '').trim().slice(0, 20)]); }
  const co = d.querySelector('footer [data-pf=company]');
  if (co && (!co.checkVisibility({ checkVisibilityCSS: true, opacityProperty: true }) || co.getBoundingClientRect().height < 40)) out.push(['hidden', 'footer company details', 'not visible']);
  const clipped = el => { for (let p = el.parentElement; p && p !== d.body && p !== d.documentElement; p = p.parentElement) { if (w.getComputedStyle(p).overflowX !== 'visible') { const r = p.getBoundingClientRect(); if (r.left >= -0.5 && r.right <= W + 0.5) return true; } } return false; };
  for (const el of d.body.querySelectorAll('*')) {
    if (!el.checkVisibility({ checkVisibilityCSS: true })) continue;
    const r = el.getBoundingClientRect();
    if (r.width <= 1 || r.height <= 1) continue;
    // SF15 (b): no browser-default control (UA grey face or outset border); (a): a button label never wraps to a second line
    if (el.matches('button, select, input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]):not([type=range])')) {
      const cs = w.getComputedStyle(el);
      if (cs.backgroundColor === 'rgb(239, 239, 239)' || cs.borderTopStyle === 'outset') out.push(['unstyled', sel(el), cs.backgroundColor + ' ' + cs.borderTopStyle]);
    }
    if (el.matches('button, .FVHMJa_pay, .BpPmcW_checkout')) {
      const boxes = [], tw = d.createTreeWalker(el, 4);
      for (let t; (t = tw.nextNode());) { if (!t.textContent.trim()) continue; const rg = d.createRange(); rg.selectNodeContents(t); for (const q of rg.getClientRects()) if (q.width > 0) boxes.push(q); }
      boxes.sort((a, b) => a.top - b.top);
      let lines = boxes.length ? 1 : 0, bottom = boxes.length ? boxes[0].bottom : 0;
      for (const q of boxes) { if (q.top >= bottom - 1) { lines++; } bottom = Math.max(bottom, q.bottom); } // a new line only when a box starts below the last one
      if (lines > 1) out.push(['wrap', sel(el), el.textContent.trim().slice(0, 40)]);
    }
    const sticks = r.right > W + 0.5 || r.left < -0.5;
    if (sticks && !clipped(el)) { outside.add(el); if (!(el.parentElement && outside.has(el.parentElement))) out.push(['out', sel(el), Math.round(r.left) + '..' + Math.round(r.right) + ' of ' + W]); }
    if (r.right < 0 || r.left > W || !el.matches(TAP)) continue;
    let b = r;
    if (el.matches('input[type=checkbox],input[type=radio]') && el.closest('label')) b = el.closest('label').getBoundingClientRect();
    // a link inside a sentence (text beside it in its parent) is exempt
    if (el.tagName === 'A' && /^inline/.test(w.getComputedStyle(el).display) && Array.from(el.parentElement.childNodes).some(n => n.nodeType === 3 && n.textContent.trim())) continue;
    const bw = el === d.activeElement || b !== r ? b.width : (el.offsetWidth || b.width), bh = b !== r ? b.height : (el.offsetHeight || b.height); // offset sizes ignore an entrance animation's scale
    if (bw < 43.5 || bh < 43.5) { const bad = owns44(el); if (bad) out.push(['tap', sel(el), Math.round(bw) + 'x' + Math.round(bh) + ' ' + bad]); }
  }
  // header (stage UI7a): left menu + logo, right search / wishlist / bag / account; at least 16px between the logo and the icons at every width; the two counts sit in the same corner of their icons
  const hdr = d.querySelector('.pSCCwa_headerInner');
  if (hdr) {
    const box = s => { const e = hdr.querySelector(s); return e && e.checkVisibility() ? e.getBoundingClientRect() : null; };
    const menu = box('.pSCCwa_shopToggle'), brand = box('.pSCCwa_brand'), icons = box('.pSCCwa_headerActions');
    if (brand && menu && brand.left < menu.right - 0.5) out.push(['header', 'logo-before-menu', Math.round(brand.left) + ' < ' + Math.round(menu.right)]);
    if (brand && icons && icons.left - brand.right < 15.5) out.push(['header', 'logo-icons-gap', Math.round(icons.left - brand.right) + 'px at ' + W]);
    const logo = box('.pf_lockup img'), bar = hdr.getBoundingClientRect(); // v42: on phones the logo centre is the header centre
    if (W <= 767 && logo && Math.abs((logo.left + logo.right) / 2 - (bar.left + bar.right) / 2) > 1) out.push(['header', 'logo-off-centre', ((logo.left + logo.right) / 2 - (bar.left + bar.right) / 2).toFixed(1) + 'px at ' + W]);
    const corner = k => { const c = hdr.querySelector('[data-pf=' + k + '-count]'), a = c && c.parentElement; if (!c || !a || !c.checkVisibility()) return null; const r = c.getBoundingClientRect(), q = a.getBoundingClientRect(); return [Math.round(q.right - r.right), Math.round(r.top - q.top)]; };
    const cw = corner('wish'), cb = corner('bag');
    if (cw && cb && (Math.abs(cw[0] - cb[0]) > 1 || Math.abs(cw[1] - cb[1]) > 1)) out.push(['header', 'count-corners-differ', cw + ' vs ' + cb]);
  }
  // UI-EMPTY: every visible empty state is centred in its content area: middle within 8px of the area's middle, the gap above no bigger than the gap below
  for (const el of d.querySelectorAll('.pf_emptyState, .P71-SG_emptyState, ._4HCqHa_empty')) {
    if (!el.checkVisibility({ checkVisibilityCSS: true, opacityProperty: true })) continue;
    let area = el.parentElement;
    while (area && area !== d.body && (w.getComputedStyle(area).display === 'contents' || !area.matches('.P71-SG_panel, .pnvDaq_content, .BpPmcW_items, ._4HCqHa_listing, main'))) area = area.parentElement; // a display:contents box has no rect
    area = area || d.body;
    const a = area.getBoundingClientRect(), r = el.getBoundingClientRect();
    // across: the whole page layout minus a visible account sidebar (an empty column must not count as the area, UI-EMPTY wishlist bug)
    const lay = area.matches('.pnvDaq_content') && area.closest('.pnvDaq_layout'), side = lay && lay.querySelector('.pnvDaq_sidebar nav');
    const H = lay && !(side && side.checkVisibility()) ? lay.getBoundingClientRect() : a;
    const dx = Math.round((r.left + r.width / 2) - (H.left + H.width / 2)), prev = el.previousElementSibling, above = Math.round(r.top - (prev && prev.checkVisibility() ? Math.max(a.top, prev.getBoundingClientRect().bottom) : a.top)), below = Math.round(a.bottom - r.bottom);
    if (Math.abs(dx) > 8) out.push(['empty', 'off-centre ' + sel(el), dx + 'px from the middle of ' + sel(area)]);
    if (above > below + 1) out.push(['empty', 'gap-above ' + sel(el), above + 'px above > ' + below + 'px below in ' + sel(area)]);
  }
  // p25: home sections are exactly one --pf-sec apart (content to content, never more); the try-on access blocks are centred and their tier rows line up
  if (d.querySelector('#try-access')) {
    for (const el of d.querySelectorAll('.pf_rise')) { el.style.transition = 'none'; el.classList.add('pf_in'); } // the scroll-in animation starts 12px low: measure the settled layout
    const tok = parseFloat(w.getComputedStyle(d.documentElement).getPropertyValue('--pf-sec')), ext = el => { let t = Infinity, b = -Infinity; for (const c of el.querySelectorAll('*')) { const r = c.getBoundingClientRect(), p = w.getComputedStyle(c).position; if (r.height > 0 && r.width > 0 && p !== 'absolute' && p !== 'fixed' && c.checkVisibility()) { t = Math.min(t, r.top); b = Math.max(b, r.bottom); } } return [t, b]; };
    const secs = [...d.querySelectorAll('main section[id], main #new-arrivals-row')].filter(el => el.checkVisibility() && !el.parentElement.closest('main section[id]') );
    const art = el => { const cs = w.getComputedStyle(el), m = /rgba?\((\d+), (\d+), (\d+)/.exec(cs.backgroundColor); return cs.backgroundImage !== 'none' || (m && cs.backgroundColor.indexOf('rgba(0, 0, 0, 0)') < 0 && (+m[1] + +m[2] + +m[3]) / 3 < 128); }; // photo / dark colour bands (hero, socials, newsletter) keep their own padding by design
    for (let i = 1; i < secs.length; i++) { if (art(secs[i]) && !art(secs[i - 1])) { const e = Math.round(secs[i].getBoundingClientRect().top - ext(secs[i - 1])[1]); if (e < tok - 1) out.push(['band-gap', '#' + secs[i - 1].id + ' > dark band #' + secs[i].id, e + 'px < ' + tok + 'px']); } // p27: a dark band never touches the content above it
      if (art(secs[i]) || art(secs[i - 1])) continue; const gap = Math.round(ext(secs[i])[0] - ext(secs[i - 1])[1]); if (gap > tok + 1) out.push(['gap', '#' + secs[i - 1].id + ' > #' + secs[i].id, gap + 'px > ' + tok + 'px']); }
    const band = d.querySelector('#offers'), grow = d.querySelector('#try-access ._3CJUpq_growth');
    if (band && grow) { const g = Math.round(band.getBoundingClientRect().top - grow.getBoundingClientRect().bottom); if (Math.abs(g - tok) > 1.5) out.push(['band-gap', 'access-grows box > maroon offers band', g + 'px, want ' + tok + 'px']); }
    const box = d.querySelector('#try-access').getBoundingClientRect();
    for (const q of ['#try-access ._3CJUpq_cards', '#try-access ._3CJUpq_growth']) { const el = d.querySelector(q); if (!el) continue; const r = el.getBoundingClientRect(); if (Math.abs((r.left - box.left) - (box.right - r.right)) > 1.5) out.push(['centre', q, Math.round(r.left - box.left) + 'px left vs ' + Math.round(box.right - r.right) + 'px right in the section']); }
    const cards = [...d.querySelectorAll('#try-access ._3CJUpq_cards ._3CJUpq_card')];
    if (cards.length === 3 && Math.abs(cards[0].getBoundingClientRect().top - cards[2].getBoundingClientRect().top) < 2) {
      const off = cards.map(c => Math.round(c.querySelector('._3CJUpq_cardHead').getBoundingClientRect().top - c.getBoundingClientRect().top));
      if (Math.max(...off) - Math.min(...off) > 1) out.push(['tier-row', '#try-access cards', 'icon row offsets ' + off.join('/')]);
    }
  }
  return out;
}
const START = Number(new URLSearchParams(location.search).get('s') || 0);
// one event per page goes to the router (/__p), which writes it to a file the PHP side reads while Chrome is still running
const log = o => fetch('/__p', { method: 'POST', body: JSON.stringify(o) }).catch(() => {});
(async () => {
  const f = document.getElementById('f');
  for (let i = START; i < PAGES.length; i++) {
    const [name, url, step] = PAGES[i], res = [];
    const bare = name.endsWith('-empty');
    for (const k of ['pratyangi-demo-bag', 'pratyangi-demo-wishlist']) { if (bare) localStorage.removeItem(k); else localStorage.setItem(k, JSON.stringify(k.endsWith('bag') ? [{ id: SKU, quantity: 2 }] : [SKU])); }
    await log({ e: 'begin', i, n: name });
    const loaded = await Promise.race([new Promise(r => { f.onload = () => r(true); f.src = url; }), sleep(30000).then(() => false)]);
    if (!loaded) res.push([name, 'timeout', 'the page did not finish loading in 30 s', '']);
    else {
      await sleep(700);
      await settle(f.contentWindow);
      let ok = true;
      try { if (step) { new Function('w', step)(f.contentWindow); await sleep(500); await settle(f.contentWindow); } } catch (e) { res.push([name, 'step', String(e), '']); ok = false; }
      if (ok) {
        const signedIn = !!f.contentDocument.querySelector('.pSCCwa_accountLink');
        for (const [kind, s, info] of measure(f.contentWindow)) res.push([name, kind, s, info, signedIn]);
        res.push([name, 'seen', f.contentWindow.location.pathname, '', signedIn]);
      }
    }
    await log({ e: 'done', i, n: name, rows: res });
  }
  await log({ e: 'end' });
})();
JS;

/** Starts (or restarts, from page $start) the headless Chrome of one width. */
function layout_launch(array &$r, string $chrome, int $w, int $start): void
{
    $r['proc'] = proc_open([$chrome, '--headless=new', '--disable-gpu', '--hide-scrollbars', '--virtual-time-budget=400000', '--window-size=' . max($w + 40, 520) . ',1000',
        '--user-data-dir=' . Tmp::profile('w' . $w . '_' . $start), '--dump-dom', 'http://127.0.0.1:' . $r['port'] . '/__w?s=' . $start], [['null'], ['file', $r['dir'] . '/out' . $start . '.txt', 'w'], ['file', $r['dir'] . '/err' . $start . '.log', 'w']], $pipes); // files, not pipes: a pipe read blocks on Windows and would freeze the watchdog
    Tmp::track($r['proc']);
    $r['last'] = microtime(true);
}

/** Stops that Chrome and everything it started. */
function layout_kill(array &$r): void
{
    if (is_resource($r['proc'])) {
        $pid = (int) (proc_get_status($r['proc'])['pid'] ?? 0);
        @proc_terminate($r['proc']);
        if ($pid > 0) {
            @exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>&1');
        }
        @proc_close($r['proc']);
    }
}

// Quick (tools\run_db.ps1 -Quick): widths 360, 390, 1024, 1440, signed in only. A page that sends no sign of life for 30 s is killed and reported by name, the run goes on
// with the next page; the whole run stops after 15 minutes. One progress line per page and width goes to the screen and to storage/logs/layout_test.log.
$quick = getenv('PF_LAYOUT_QUICK') === '1';
$runWidths = getenv('PF_LAYOUT_WIDTHS') ? array_map('intval', explode(',', getenv('PF_LAYOUT_WIDTHS'))) : ($quick ? [360, 390, 1024, 1440] : $widths); // shortcut: a few widths for a quick re-run; the full run ignores it
$deadline = microtime(true) + 900;
$logFile = dirname(__DIR__) . '/storage/logs/layout_test.log';
@mkdir(dirname($logFile), 0777, true);
$say = static function (string $line) use ($logFile): void {
    echo $line . "\n";
    @file_put_contents($logFile, date('H:i:s') . ' ' . $line . "\n", FILE_APPEND);
};
$found = [];
$say('layout test: ' . ($quick ? 'QUICK ' : '') . 'widths ' . implode(',', $runWidths) . ', ' . count($pages) . ' pages, DEMO_UI=' . (getenv('PF_TEST_DEMO_UI') ?: 'false'));
foreach ($quick ? [true] : [false, true] as $signedIn) {
    $label = $signedIn ? 'in' : 'out';
    $runs = [];
    $port = 8200;
    foreach ($runWidths as $w) {
        $dir = $tmp . '/w' . $w . $label;
        mkdir($dir);
        file_put_contents($dir . '/wrap.html', '<!doctype html><body style="margin:0"><iframe id="f" style="width:' . $w . 'px;height:900px;border:0;display:block"></iframe><script>const SKU=' . json_encode($sku) . ',PAGES=' . json_encode($pages) . ';' . $js . '</script>');
        BrowserRig::router($dir);
        $runs[$w] = ['dir' => $dir, 'port' => $port, 'proc' => null, 'seen' => 0, 'last' => 0.0, 'begin' => null, 'done' => false, 'finished' => false,
            'server' => BrowserRig::serve($dir . '/router.php', $port, ['PF_CC_SMS' => 'true', 'PF_CC_COOKIE' => $signedIn ? $cookie : '', 'PF_CC_ALL' => '1'])];
        layout_launch($runs[$w], $chrome, $w, 0);
        $port++;
    }
    while (array_filter($runs, static fn (array $r): bool => !$r['done'])) {
        $expired = microtime(true) > $deadline;
        foreach ($runs as $w => &$r) {
            if ($r['done']) {
                continue;
            }
            if ($expired) {
                layout_kill($r);
                $r['done'] = true;
                $found['whole run|' . $w . '|' . $label . '|timeout|15 minute limit'] = 'the run was stopped after 15 minutes';
                $say('TIMEOUT whole run stopped at 15 minutes (width ' . $w . ')');
                continue;
            }
            $chunk = substr((string) @file_get_contents($r['dir'] . '/progress.txt'), $r['seen']);
            $nl = strrpos($chunk, "\n");
            if ($nl !== false) {
                $r['seen'] += $nl + 1;
                foreach (explode("\n", substr($chunk, 0, $nl)) as $line) {
                    $e = json_decode($line, true);
                    $now = microtime(true);
                    if (!is_array($e)) {
                        continue;
                    }
                    $r['last'] = $now;
                    if ($e['e'] === 'begin') {
                        $r['begin'] = [$e['i'], $e['n'], $now];
                    } elseif ($e['e'] === 'done') {
                        $n = 0;
                        foreach ($e['rows'] as $row) {
                            [$page, $kind, $selector, $info] = $row + [null, null, null, ''];
                            if ($kind === 'seen') {
                                // the signed-in run must really be signed in on the shop pages, the signed-out run must not be
                                if ($page === 'new-arrivals') {
                                    $t->same($signedIn, $row[4] ?? null, 'width ' . $w . ': signed-in state of the header');
                                }
                                continue;
                            }
                            $found[$page . '|' . $w . '|' . $label . '|' . $kind . '|' . $selector] = $info;
                            $n++;
                        }
                        $say(sprintf('%-26s %4dpx %-3s %6d ms  findings=%d', $e['n'], $w, $label, (int) (($now - ($r['begin'][2] ?? $now)) * 1000), $n));
                    } elseif ($e['e'] === 'end') {
                        $r['finished'] = true;
                    }
                }
            }
            $running = (bool) (proc_get_status($r['proc'])['running'] ?? false);
            if ($r['finished']) {
                layout_kill($r);
                $r['done'] = true;
                continue;
            }
            if (microtime(true) - $r['last'] > 30 || !$running) {
                // no sign of life for 30 s (or Chrome died): that page failed; start again after it
                $i = $r['begin'][0] ?? -1;
                $name = $r['begin'][1] ?? 'start of the run';
                layout_kill($r);
                // FONTS1: a freshly started headless Chrome sometimes stalls on its first page (no page fault): retry that page once, report only a second hang
                $retryAt = max($i, 0);
                if (empty($r['retried'][$retryAt])) {
                    $r['retried'][$retryAt] = true;
                    $say(sprintf('RETRY %-21s %4dpx %-3s no progress for 30 s: Chrome restarted on the same page', $name, $w, $label));
                    $r['begin'] = null;
                    layout_launch($r, $chrome, $w, $retryAt);
                    continue;
                }
                $found[$name . '|' . $w . '|' . $label . '|timeout|no answer in 30 s'] = $running ? 'the page hung twice (no progress for 30 s)' : 'Chrome stopped twice while measuring this page';
                $say(sprintf('HANG %-22s %4dpx %-3s no progress for 30 s twice: killed, continuing with the next page', $name, $w, $label));
                if ($i + 1 >= count($pages)) {
                    $r['finished'] = true;
                    $r['done'] = true;
                } else {
                    $r['begin'] = null;
                    layout_launch($r, $chrome, $w, $i + 1);
                }
            }
        }
        unset($r);
        usleep(250000);
    }
    foreach ($runs as $w => $r) {
        $t->ok($r['finished'], 'width ' . $w . ' ' . $label . ': every page was measured');
        layout_kill($r);
        BrowserRig::stop($r['server']);
    }
}
$groups = [];
$lines = [];
foreach ($found as $key => $info) {
    [$page, $w, $state, $kind, $selector] = explode('|', $key, 5);
    $lines[] = "$page $w $state $kind $selector ($info)";
    $groups["$kind $selector"][] = "$page@$w$state";
}
@mkdir(dirname(__DIR__) . '/.claude/snapshots/m1', 0777, true);
file_put_contents(dirname(__DIR__) . '/.claude/snapshots/m1/layout-failures.txt', implode("\n", $lines) . "\n");
uasort($groups, static fn (array $a, array $b): int => count($b) <=> count($a));
foreach (array_slice($groups, 0, 40, true) as $what => $where) {
    echo 'FAIL ' . count($where) . 'x ' . $what . '  e.g. ' . implode(', ', array_slice($where, 0, 3)) . "\n";
}
echo 'FAIL total: ' . count($found) . ' findings, ' . count($groups) . ' distinct kind+selector' . "\n";
$t->test('no layout findings (full list in .claude/snapshots/m1/layout-failures.txt)', function () use ($t, $found): void {
    $t->same(0, count($found));
});
exit($t->finish());
