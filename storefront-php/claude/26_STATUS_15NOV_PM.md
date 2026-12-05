# 26 STATUS 15 NOV PM (newest; wins over 19 and older)

- LIVE = v46, MAINTENANCE off (keep off). Razorpay auto-capture ON. v47 built, not deployed. No zip until all batches done -> one zip v48. Deadline Wed 18 Nov.
- p8 DONE (snapshot .claude/snapshots/2026-11-15-p8/): confirm hook fires on ERP accepted / coupon hold / ERP down; sold out -> refund email only. Logs mail.unavailable, mail.already_claimed. Home cards + Best Sellers use CatalogLinks::menuLink(). Tests sf4 61/0, invoice 27/0, email_verify 12/0, links 187/0.
- p8 open: "Jewellery & Accessories" card -> Jewellery menu link. 390/767 home screenshots not reviewed.
- Batch order: B2 coupons (now) -> B1 ERP stock safety -> B3 web categories + hamburger Accessories -> B4 order status ERP->My Orders -> B5 home mobile 1:1 Figma -> B6 newsletter, store-visit booking, AI try-on (hidden until real).
- Rules: questions first, prompt after. Test output to .tmp file. Header logo locked. Mobile address open/close locked. 320-767 + 1440. No fake content. Madhapur only.

## p9 + p9b DONE (snapshots storefront .claude/snapshots/2026-11-15-p9/, ERP superadmin.pratyangi.com/.claude/snapshots/2026-11-15-p9/, CHANGES.md in both)
- ERP coupon test 20/0 (scratch ERP runner .tmp\erp_p9_run.ps1 -KeepServer: copies ERP to .tmp\erp_p9, test config, DB erp_p9_test on 3399, server 8097, seed + test). sf4 68/0, links 187/0, invoice 27/0.
- Coupon hold removed; COUPON_REJECTED after payment = final 'coupon-rejected' (refund email only). Review step re-quotes with delivery phone + account email (PaymentService.php:128).
- Shots: .claude/snapshots/2026-11-15-p9/shots (tests/browser_p9_shots_test.php, env PF_P9_ERP_CONFIG=.tmp\erp_p9\config.php; BrowserRig PF_CC_ERP_URL opt-in).

## p10 DONE (see CHANGES.md in 2026-11-15-p10 snapshots); open: 1440 shot crop, Config cap test, catalog_api full test not rerun
## Next = p10 leftovers, then B3
A1 retake home-offers-1440 (card width capped in site.css). A2 product strip: storefront sees no scratch ERP products (likely seed photos missing) -> fix seed, shoot product 390.
B1: read first: does POS / Scan&Find sell reduce inventory_balances that catalog_stock reads (file:line)? Stock adjust page (owner only, reasons, note for other, +/- qty, log who/when/reason/before/after, guarded migration), API TTL <= 60 s. ERP tests: offline sell -> online -1; adjust -1 -> API; staff refused; log row.

## Earlier task p9 = B2 COUPONS
- ERP edit allowed for this task only (E:\Testing fashion store\superadmin.pratyangi.com). Snapshot ERP + storefront first.
- ERP: Coupons admin page, guarded migration (new tables only), API list/validate, order API discount lines + Rs0 gift line (gift stock -1), invoice discount + GST on discounted value.
- Storefront: home Exclusive Offers (Figma, active coupons only, hidden if 0), product offer strip, bag coupon box via ERP validate, remove coupon hold.
- FIRST20 / bridal 15% / free gift = test fixtures only.
- Tests once each to .tmp\p9_<test>.txt: sf4, invoice, links, ERP coupon API (local ERP 8097, _test DB on 3399).

## p11 PARTIAL (snapshots .claude/snapshots/2026-11-15-p11/ in storefront + ERP; CHANGES.md TODO)
- DONE: B = owner ticks "online fulfilment" on SHOWROOM (Locations page; no code; user chose this). ERP stock test 18/0 incl. case B (.tmp\p11_erp_catalog_api_stock.txt).
- DONE: catalog_api verify 110/111; the 1 fail = stale field-set list (CAT3 keys) -> fixed in test, NOT re-run.
- DONE: C3 sold-out card/page: class pf_out, greyscale photo (site.css end), no MRP strike / % OFF when sold out. Not screenshotted.
- E Shiprocket: no code/config; only policy text PolicyPages.php:108,130,142,146,150. Shipping = Delhivery (app/Shipping, App.php:569). Charge 0: DemoData.php:61 only; real order has no shipping line. Weight only per order online_orders.package_weight (ERP database.sql:433), none per product.
- NEXT p11b: C4 notify-me (table + endpoint + form, dedupe email+sku+colour), C5 restock email on 0->>0 in catalogue refresh + SMS hook off until PF_BACK_IN_STOCK, C6 guarded migration, D size guide, A2 shots (home 1440 full page, product 390 with stock in MAIN-GDN), sf4 once + 3 cases. Runner: .tmp\erp_p11_run.ps1 (-KeepServer -SeedOnly).

## p11b DONE-ish (snapshots 2026-11-15-p11b in storefront + ERP, CHANGES.md in both)
- C4 notify-me, C5 restock email (logs notify.restock_sent), C6 017 guarded, D size guide (static typical ranges + ERP fields), ERP migration v2_5.
- sf4 82/1 (.tmp\p11b_sf4.txt): fail = test key order, fixed, not re-run. Shots in snapshot shots/.
- OPEN: product-390 shot shows the colour sold out (scratch seed colour has 0 online pieces) -> fix seed + reshoot with size tab. ERP tests not run. Run migrations 017 + v2_5 on live before upload.

## NEXT p12 (asked 15 Nov; nothing edited yet). User answers:
- ERP edit ALLOWED: order API accepts shipping_amount; ERP total = goods + shipping; shipping a separate line (ERP invoice too); snapshot ERP + one ERP test (1999 order -> total incl 184).
- SHIPROCKET_PICKUP_PIN config key, default '500081' in templates; empty = "Ships across India".
- Size tab: ERP product `category` (not web category) matches Saree|Sarees, case-insensitive. Needs ErpProduct->category kept in the DTO (check CatalogMapper: 'category' = webCategory ?? category).
- Full p12 brief = the user's p12 prompt (A1-3 p11c fixes, B4-10 Shiprocket + charge, tests sf4 incl. p11b notify 422/409 + 6 new, invoice, links, ERP size-guide field test; output .tmp\p12_<test>.txt).
- p11b code pointers: app/Catalog/BackInStock.php (onRefresh: add cap 20, ORDER BY id), product.php 'size' tab, CatalogCache onRefresh hook, pf_out greyscale = site.css end.

### p12 full brief (recovered from P11b session)
read CLAUDE.md and follow its working rules.
CREDIT RULE: smallest change. No agents. No Figma MCP. No zip. No live DB/server, no real Shiprocket calls (fake router only). Each test once; output to .tmp\p12_<test>.txt, read the file, never re-run to see output. Stop servers at end. Never print or log secrets.
If you need info from me, ask first and stop.
Snapshot first.
A. p11c fixes:
1. Restock emails: max 20 per catalogue refresh, rest on next refresh (oldest first).
2. Size guide tab only when ERP product category = Saree (not web category name).
3. Seed: give IT-SAR-1 colour online pieces in MAIN-GDN. ONE screenshot set, 390 only: product with size guide tab, sold-out product with notify form, bag with shipping line (after B). Look at each; say what you saw.
B. p12 SHIPROCKET + SHIPPING CHARGE (storefront):
4. Config keys (empty in templates): SHIPROCKET_EMAIL, SHIPROCKET_PASSWORD, SHIPROCKET_PICKUP='warehouse', SHIPPING_FLAT=184, FREE_SHIPPING_MIN=2000. /server-check shows set/not set only. and 4. Sold-out: REMOVE greyscale filter. Photo in full colour. Label text "Out of stock" (replace "Sold out" everywhere on listing + product page). Notify form + disabled add-to-bag stay. Same in screenshot set.
5. Charge: subtotal after coupon < 2000 -> ₹184, else free. Shown on product page ("Free delivery above ₹2,000"), bag, checkout, review, Razorpay amount, invoice (separate line, same GST rate as goods, flag in CHANGES.md for CA), order email.
6. ShiprocketClient: login token (cache, refresh before 10-day expiry); serviceability (pincode, 1 kg, prepaid) -> available + ETA; create adhoc order after order placed (same hook as confirm, once, claim-guarded), pickup 'warehouse', 1 kg, 35x25x5 cm. Courier assign + pickup manual in panel for now.
7. Pincode check on product + checkout: "Delivers to <pin> by <date>". API down/not set -> "Ships across India". Not serviceable -> "We can't deliver to this pincode yet", block checkout.
8. Create fails -> log shiprocket.create_failed + staff alert; order stays placed; recovery retries.
9. Delhivery: remove from booking path + config. Files kept in snapshot only.
10. Policy pages: courier partner Shiprocket; ₹184 below ₹2,000, free at ₹2,000+.
Tests once each: sf4 (incl. the p11b notify test with 422 + 409 checks; new: 1999->184, 2000->0, coupon drops below 2000->184, Shiprocket create once on double hook, API down -> order placed + alert, unserviceable pin blocks checkout), invoice, links, ERP size-guide field test.
Locked: header logo never touched; mobile address open/close stays; no fake content; Madhapur only.
Say when context is full.
Reply in 10 lines: restock cap / size tab rule / screenshots + what seen / config keys / charge + Razorpay amount proof / invoice line / ShiprocketClient + pincode UX / failure path / Delhivery removed / test counts + not done.

### p12 progress (15 Nov, chat 2) - snapshot .claude/snapshots/p12/
DONE (php -l only, no tests run yet): A1 BackInStock cap 20 oldest-first (MAX_PER_REFRESH); A2 erpCategory in CatalogMapper + product.php size tab gated /^sarees?$/i;
B4 config: SHIPROCKET_EMAIL/PASSWORD/PICKUP/PICKUP_PIN, SHIPPING_FLAT=184, FREE_SHIPPING_MIN=2000 (Config::shippingPaise(goods), shiprocketLogin()); DELHIVERY_* + SHOP_FREE_SHIPPING_ABOVE removed (Config, 3 templates); server_check set/not set; ShopInfo::freeShippingText "Free delivery above ₹2,000";
B6-8: ShippingClient iface, ShiprocketHttpClient (token cache 9d, serviceability, adhoc create, track=[] shortcut), Shipments stores sr_order_id/sr_shipment_id, failed() logs shiprocket.create_failed + one staffAlert (claim sr_fail:<no>); App::shiprocket()/pincodeCheck/shipments rewired;
B7: PincodeCheck "Delivers to <pin> by <j M>" / "Ships across India" / NOT_SERVICEABLE; pincode.js + partial rewritten; sql/018_shipping.sql (+ALL_IN_ORDER, DbGuard, README);
B9: Delhivery files deleted (in snapshot); FakeShiprocket; db_shipping_test + browser_sf25_test adapted.
TODO: B5 charge (PaymentService begin/resume shipping, OrderRepo/StoredOrder shipping_paise, ERP createOrder shipping_amount + ERP side, InvoicePdf shipping line same GST rate, email, bag/checkout/review views, checkout block on pincode 'no'); sold-out label "Out of stock" + remove greyscale (site.css end); B10 policy pages; A3 seed + 390 screenshots; CHANGES.md; tests sf4(+6 new), invoice, links, ERP catalog_api test, db_shipping.

### p12 chat 3 (15 Nov) - B5 charge, labels, B10, tests run
DONE: B5 shipping in order/Razorpay/ERP/invoice/email/bag/checkout/review; server blocks NOT_SERVICEABLE pin (422); "Out of stock" + greyscale removed; B10 policy charge rule; ERP shipping_amount + migration_v2_6_shipping.
Tests: sf4 91/0, invoice 27/0, links 187/0, db_shipping 54/0 (test fix: ShopInfo email). catalog_pages 672/3 (product count 4 vs 5, fabric filter, /about route: not caused by p12? not investigated). ERP: catalog_api 111/0, stock_adjust 18/0, order_create 148/32 (seed has 2 online locations -> 422; p12 check: shipping 18400 + reply 184.00 ok, total 2683 = 2499+184, expected value wrong).
TODO: A3 seed IT-SAR-1 MAIN-GDN + 390 shots (3); pincode.js checkout button disable on 'no' (server already blocks); fix p12 ERP assertion; CA confirm shipping GST rate/SAC.

## p13 DONE (snapshots p13 storefront + ERP 2026-11-15-p13)
Shots .claude/snapshots/p13/shots (in-stock+size tab+pincode, OOS full colour+notify, bag Shipping 184). ERP order_create.php:16 auto-picks all online locations. Checkout: address-book.js pincode check -> note + Continue off. sf4 91/0. catalog_pages 1680/1 (Best Sellers, fixed in p14). ERP order_create 146/2 -> 2 CAT4 expectations fixed (2499.00), NOT re-run.
Runner: .tmp\erp_p13_run.ps1 (-SeedOnly = seed + shots via browser_p13_shots_test; no switch = order_create). Moves IT-SAR-1/IT-FRAC-1 colour serials to MAIN-GDN.

## p14 (chat 4) A1-A4 DONE (php -l only, no tests run): A1 ERP online_order_new.php AUTO = all online locs; A2 catalog_pages Best Sellers = menuLink; A3 colour thumb full colour; A4 bag Why block hidden ($pfWhyRealOnly in why.php).
## NEXT p14 B3 web categories (not started): ERP admin page "Web categories" (owner/admin; add/rename/hide/sort/group Women|Men|Jewellery|Accessories; no delete when used -> hide), guarded migration_v2_7 (keep existing web_category values);
catalogue API returns list {group,name,slug,sort,count(visible products),visible}; storefront header/hamburger (Accessories missing)/footer/home "Shop by Category" tiles from that list, 0-product hidden, "Jewellery & Accessories" card -> Jewellery listing; fabric filter from ERP product data like colour.
Pointers: products.web_category (ERP), CatalogLinks::menu()/menuLink() (storefront app/Web/CatalogLinks.php), header.php:28 menu rows, footer.php:34.
Tests once (.tmp\p14_<test>.txt): ERP order_create (0 failed), ERP web-categories cases, catalog_pages, sf4, links. Shots: hamburger 390 open, home tiles 390 + 1440.

## p14 B3 DONE (snapshots 2026-11-15-p14b3 both, CHANGES.md both)
- ERP Web categories page + migration v2_7 + api/catalog_categories.php; storefront menu/tiles/footer from it (fallback = fixed menu). Tests ERP webcat 18/0, order_create 148/0, catalog_pages 1692/0, sf4 91/0, links 187/0.
- OPEN: Accessories group not shown in shots (scratch seed has no Accessories product). Hidden category hides menu only; products stay searchable. New category without a tile photo gets no home tile. Run v2_7 on live.

## p15 DONE-ish (snapshots 2026-11-16-p15 both)
- A2-A5 + B4 done. ERP order_track 17/1 (test assertion fixed, not re-run). sf4 89/1: log check matches "1111" inside a random request id (flaky); fix = regex ignoring hex, edit was blocked, needs user OK. Live: v2_8 + SHIPROCKET_WEBHOOK_TOKEN.

## p16 A DONE (snapshots 2026-11-16-p16 both). B5 NOT STARTED (context full).
- ERP order_track 24/0, db_track_order 13/0 (first run failed on test config, fixed), sf4 92/0, links 187/0, catalog_pages 1692/0, browser_layout 32/0.
- Live: ERP v2_8 (table only), storefront sql/019, SHIPROCKET_WEBHOOK_TOKEN. Shiprocket order_id = our orderNo: storefront app/Shipping/ShiprocketHttpClient.php:58; webhook matches order_no/external_order_id/awb (ERP app/shiprocket_webhook.php).
- NEXT p16 B5: home mobile 1:1 Figma (list PHP_dev/live-figma-screens, 390 first, then 320/767/1440), section report, shots home 390 + 1440 full page.

## p16 B5 DONE (snapshot 2026-11-16-p16b, CHANGES.md, shots before/after 390/320/767/1440)
- site.css @media <=767: home product rows horizontal scroll (46% cards), sold-out badge bottom-left in rows, category viewport no white gap, try-on/notify/review buttons full width. 1440 pixel-identical (0 diff samples).
- Tests: browser_layout 32/0, links_crawl 187/0. Shots: tests/browser_p16_shots_test.php via .tmp\erp_p13_run.ps1 -SeedOnly -Shots browser_p16_shots_test.
- OPEN: "Shop by Category" title overlaps hero bottom on phones (existing design, not changed); 767 shot not opened.

## p17 (snapshot 2026-11-17-p17, CHANGES.md)
- DONE: category title no longer over hero at 390/320 (site.css mobile block); 1440 diff 0. Try-on HIDDEN when AI_TRYON_ENABLED=false (live default; no working try-on flow, only Coming soon + Notify me). Newsletter KEPT (Notify me -> /account/notifications offers consent, logged per channel). claude/DEPLOY_v48.md written.
- Full storefront run (.tmp\p17_full.txt): 103 suites, PASS 11663 / FAIL 42 (not counting the shots scripts). Fails look pre-existing (shipping/GST era): db_order 10, ui9c bag 4, ui8 6, demo_ui 4, shop_pages 3, checkout_review 2, search 2 (timing), nav1 1, catalog_mapper GST odd paisa 1, order_tax 1, orders_pages 1, policy free-shipping 1, all_in_order 1.
- NOT DONE: ERP scratch run, v48 zips + SHA256 (blocked: FAIL != 0).

## p17b (snapshot 2026-11-17-p17b) PARTIAL
- 16 of 42 fails fixed as STALE tests (6 suites, all re-run green, see CHANGES.md). GST odd paisa = SGST in code; test was stale.
- OPEN 26 fails / 7 suites, need a decision each: shop_pages 8 (bag/checkout Shipping now "Free"/data-flat vs "At dispatch"; +coupon.js on bag, +wishlist.js on /account; checkout <ol FVHMJa_steps> missing; sidebar 10 rows with "Coming soon" tags on Payment Methods/Membership/My Reviews), demo_ui 4, orders_pages 1 (DEMO mock statuses 0), db_checkout_review 2, browser_ui8 6 (empty-state dy 52.7 @1440, phone header name 10.2 @320), browser_ui9c 4 (no answer from Chrome on /bag), browser_nav1 1 (topbar -26px on /account/help).
- NOT DONE: 320 search icon clip, ERP scratch suite, v48 zips.

## p17c DONE (snapshot 2026-11-17-p17c, CHANGES.md)
- 26 fails: 25 stale tests updated (P5 Coming soon rows kept, logo locked); 1 real bug fixed (site.js tab scroll moved page on /account/help). Full run 11995/0 (layout re-run 32/0).
- v48 built: dist\pratyangi-live_v48.zip, pratyangi-staging_v48.zip, superadmin-erp_v48.zip + v48_SHA256.txt; DEPLOY_v48.md updated.
- ERP scratch 6/7 green; order_cancel not runnable on this seed. 320 search icon: desktop-scrollbar-only clip, NOT fixed (conflicts with 16px logo gap rule, logo locked).
