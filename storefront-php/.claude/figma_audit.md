# Figma component audit (14 Nov 2026, read-only)

Sources: `PHP_dev/live-figma-screens/` (22 screen PNGs) + 35-52.png (all opened: green title labels only, no components) + `docs/Figma/desktop-home_3-12048.png`. `docs/Figma/update/*` = same frames at 2x, skipped. All frames are **desktop** (1440 wide); dialogs 433-1233 wide. **No mobile frames.**
Code read: shop/checkout.php, shop/checkout_review.php, shop/bag.php, shop/account.php, orders/detail.php, orders/list.php, partials/account_nav.php + grep of views/JS. CSS not opened (class names only) -> visual "OK" means structure matches, not pixels.

**Live route use of demo/step_payment.php: NO.** It is reached only via DemoPages, which exists only when `DEMO_UI=true`, and DEMO_UI is ignored on live (`config.live.example.php`). But live `shop/checkout.php` and `shop/checkout_review.php` still draw a **3-step bar with "Payment"** -> BLOCKER (user rule).

Legend: OK / DIFF / MISSING / EXTRA. Severity: BLOCKER, MAJOR, MINOR, CONFLICT (user rule beats Figma), SKIP.

## Part A: component inventory (fix once, list = screens it fixes)

| # | Component | Figma PNG(s) | Ours (partial / class) | Status | What differs | Fixes screens |
|---|---|---|---|---|---|---|
| A1 | Top bar (promo left, Track Order / Help / Store Locator right) | all screens | partials/header.php `pf_topbar` | DIFF | Promo text "Free Shipping above ₹1,999 / Easy Returns / Authentic Handlooms" shown only in DEMO_UI; live uses config announcements. Keep (no fake promise) = CONFLICT on promo text | all |
| A2 | Header (Shop menu, centre logo, pill search, bag, user icon) | all | partials/header.php | OK (structure) | search placeholder "Search for sarees, collections…" not verified | all |
| A3 | Breadcrumb Home > My Account > X | dashboard, orders, addresses, wishlist, reviews, notif, help, payment, membership, product, new arrivals, bag | partials/crumb.php | DIFF | Bag frame has crumb (Figma label wrongly says "My Orders"); our bag has none. Checkout frames have none (OK) | bag |
| A4 | Page heading (serif gold H1 + maroon sub) | all pages | `FVHMJa_heading`, `pnvDaq_heading` | OK | – | all |
| A5 | Checkout step bar | checkout Address, Payment, order review | `FVHMJa_steps` (3 steps) | DIFF / CONFLICT | Must be 2 steps: Delivery, Review & Place Order | checkout, review |
| A6 | Back button on each checkout step | none in Figma | review has "Edit Address"/"Edit Cart" links only | MISSING (user rule) | Add "← Back" on step 1 (to /bag) and step 2 (to /checkout) | checkout, review |
| A7 | Account side menu (9 rows + Logout outline btn) | dashboard, orders, addresses, wishlist, reviews, notif, help, payment, membership | partials/account_nav.php `pnvDaq_sidebar` | OK | Ours adds a "Privacy" row = EXTRA (keep, legal need) | 9 account pages |
| A8 | Primary button (maroon gradient, lock icon + arrow) | checkout, review, bag | `FVHMJa_pay`, `BpPmcW_checkout` | OK | – | checkout, review, bag |
| A9 | Secondary outline button (cream fill, gold border, "View Details >") | orders, dashboard, reviews | `pf_emptyBtn pf_emptyGhost` | DIFF | Ours = generic ghost; Figma cream bg + gold text + chevron | orders, dashboard, detail |
| A10 | Text link button ("+ Add New Address", "Edit Cart", "Edit") | checkout, addresses, review | `FVHMJa_addAddress`, `pf_reviewEdit` | OK | Figma "Edit Address" is an outlined pill; ours text link -> MINOR | review |
| A11 | Text input | all forms | theme inputs | OK | – | all |
| A12 | Select / dropdown ("Sort by", "Qty: 1 v", State) | orders, wishlist, notif, new arrivals, checkout summary, dialog | listing.js sort; address dialog | DIFF | Orders page has no Sort/Search; summary Qty dropdown missing on checkout | orders, checkout |
| A13 | Radio (address pick, payment choice) | checkout, addresses, payment | `FVHMJa_radio`, `FVHMJa_radioMark` | OK | Addresses page in Figma has radios; ours shows no radio on /account/addresses | addresses |
| A14 | Checkbox ("Set as default", filters) | dialog, new arrivals | dialog + listing | OK | – | dialog, listing |
| A15 | Address card (type, DEFAULT chip, name, lines, phone, Edit \| Delete) | checkout, addresses | `FVHMJa_address` | OK | Figma shows ALL addresses at checkout; ours shows picked one + "Change" (SF18). Keep ours = MINOR | checkout, addresses |
| A16 | Address dialog (left list + right form, type tiles Home/Office/Other, +91 phone, pincode + Check Pincode, label, default tick) | Address management dialog | partials/address_dialog.php | not compared in detail (dialog markup not opened) | Verify left list + "⋮" menu exists | checkout, addresses |
| A17 | Product card (image, maroon name, price + strike MRP) | bag, product, dashboard, wishlist, new arrivals, home | partials/products.php | OK | MRP strike only if real MRP field (no fake) | 6 |
| A18 | Wishlist heart + share icon on PDP | product | product.php | DIFF? | share icon not found by grep -> MINOR | product |
| A19 | Bag item row (img, name, colour, tag chips, size/length, qty stepper, Move to Wishlist, Remove, price/MRP/%OFF) | shopping bag | bag-page.js | OK (structure) | Tag chips + %OFF only from real data | bag |
| A20 | Qty stepper (– 1 +) | bag, product, review table | bag-page.js, product.js | DIFF | Review table in Figma has stepper; ours review lines = bag-page.js checkout mode (verify) | review |
| A21 | Summary box (Order Summary, items mini-list w/ delete + Qty, coupon, Price Details, Total Amount pink box, saving pill, CTA, assurance line) | checkout, review, bag | `FVHMJa_summary`, `BpPmcW_summary` | DIFF | Ours: Shipping "At dispatch", no Discount row, no saving pill (correct, no fake). Total box tint + "Inclusive of all taxes" wording differ -> MINOR | checkout, review, bag |
| A22 | Coupon box ("Have a Coupon Code?" + input + Apply, collapsible) | checkout, review, bag | `pf_coupon` (review only, only if couponsOn) | DIFF | Missing in checkout summary & bag when coupons on; Offers card shows "Coming soon" badge = against rule (empty = hide) | checkout, review, bag |
| A23 | Coupon-applied card (green, "You save", delete) + free-shipping card | review | – | MISSING | Build as data slot (only when coupon applied / real free-ship rule) | review |
| A24 | Assurance icon row (Free Shipping / Easy Returns / 100% Secure / Authentic) | review, product, bag (Why) | partials/why.php; `FVHMJa_assurance` | DIFF | Review page lacks 4-icon row; claims need approval (CONFLICT if not real policy) | review, product |
| A25 | Status chip (dot + Delivered/Shipped/Cancelled + date line) | orders, dashboard | `pf_ordPill` | DIFF | Figma = coloured dot + text + 2nd line date; ours = pill | orders, dashboard, detail |
| A26 | Order card (Order ID, placed/items/total, thumbnails +N More, status, View Details + Buy Again/Track Order) | order dashboard | orders/list.php `pf_ordRow` (one-line row) | DIFF (big) | No thumbnails, no "+N more" tile, no two buttons, no "Buy Again" | orders, dashboard |
| A27 | Recent-order row (thumb, name, order no, date, status, View Details/Track Order) | dashboard | orders/list.php reused | DIFF | same as A26 | dashboard |
| A28 | Timeline / progress | (no Figma) | `pf_ordTl`, `pf_placedSteps` | n/a | – | detail, success |
| A29 | Tabs (Description / Product Details / Shipping & Returns; Reviewed / Pending) | product, reviews | product.php, demo/reviews.php | OK | – | product, reviews |
| A30 | Dialog: confirm (round icon, serif title, text, Cancel + maroon Yes) | Logout, Delete Review | account.js has "Yes, Delete"; **no "Yes, Logout"** | MISSING (logout) | Logout runs at once; Figma asks to confirm | all account pages |
| A31 | Dialog: photo crop | Update Profile | account.php `pf_photoDlg` | OK | Figma "JPG or PNG, max 5 MB"; ours "JPG, PNG or WebP, max 2 MB" (real limit wins) | dashboard |
| A32 | Review card (img + "N+ Images", name, colour, stars, text, date, Edit Review / Delete) | reviews | demo/reviews.php (used by real ReviewPages) | OK | – | reviews |
| A33 | Rating stars (input 5 large, display small) | product, reviews, edit review, delete | reviews.js, product.php | OK | PDP "4.5 ★ (128)" only from real reviews | 4 |
| A34 | Review tag chips (+ Fabric Quality…) + photo uploader tiles | Edit Reviews | demo/review_edit.php | not verified | grep found "Update Review" only | edit review |
| A35 | Empty state | (none in Figma) | partials/empty_state.php | n/a | – | all |
| A36 | Info banner ("Saved with love", pink) | wishlist | catalog/wishlist.php | OK | "saved for 30 days" is a promise; keep only if true | wishlist |
| A37 | Pagination (‹ 1 2 3 … 13 ›) | orders, wishlist, new arrivals | listing.js / CatalogHtml | DIFF | Missing on orders + wishlist | orders, wishlist |
| A38 | Search box in page (orders search) | order dashboard | – | MISSING | | orders |
| A39 | Filter sidebar (Categories, Filters, Price range slider, Fabric, Colour dots, Occasion, Availability) | new arrivals | listing.php | OK (structure) | colour dots not verified | listing |
| A40 | Stat tiles (4 coloured: orders, wishlist, addresses, membership) | dashboard | `P71-SG_stat` | DIFF | 3 tiles live (membership = demo only, correct); Figma tints per tile -> MINOR | dashboard |
| A41 | Profile hero card (photo + camera, Hello name, "Welcome to Pratyangi Fashions", member chip, since, lotus) | dashboard | `P71-SG_profile` | DIFF | Missing "Welcome to Pratyangi Fashions" line; ours adds Edit-details panel (EXTRA, needed) | dashboard |
| A42 | Help topic tiles (icon circle, title, sub, chevron) + contact tiles + FAQ accordion | Help & Support | partials/help_support.php | OK (grep found all 3) | Phone/email must be real (Figma email has typo); "Live Chat" only if exists | help |
| A43 | Notification row (thumb/icon, title, text, time, chevron) grouped Today/Yesterday | Notifications | – | SKIP | No feed in code -> keep empty state, but **drop "Coming soon" badge** (rule: hide) | notif |
| A44 | Payment-method list (UPI / Card / COD with logos) | checkout Payment, Payment | `FVHMJa_paymentChoices` (one Razorpay row) | CONFLICT | COD off; one Razorpay row is correct | checkout, payment |
| A45 | Footer (logo, tagline, socials, 4 link cols, Secure Payments chips, App Store / Google Play, ©) | all | partials/footer.php | DIFF | "COD" + "EMI" chips and app badges = fake (COD off, no app) -> CONFLICT keep out; "since 1985" claim needs approval | all |
| A46 | Delivery options cards (Standard FREE / Express ₹99) | checkout Address | one "Standard Delivery" card | CONFLICT | No real Express/FREE -> keep one card | checkout |
| A47 | "Email for receipt (optional)" | (not in Figma) | checkout_review.php `pf_receiptEmail` | OK (user rule) | Show only for mobile-only accounts? currently always shown when pay on | review |

## Part B: per screen

| Screen | Component (Figma order) | Status | Fix | Sev | Min |
|---|---|---|---|---|---|
| checkout Address | A1 top bar, A2 header | OK | – | – | 0 |
| | A5 step bar 3 steps | DIFF | `$steps` -> 2 (Delivery, Review & Place Order) in checkout.php + checkout_review.php | BLOCKER | 15 |
| | A6 back button | MISSING | "← Back to bag" link above card | BLOCKER | 15 |
| | Delivery Address card + A15 cards | OK | – | – | 0 |
| | A46 Delivery Options | DIFF | keep one real card; title "Delivery Options" + sub "Choose a delivery option…" vs ours "Delivery" | MINOR | 10 |
| | Payment card (ours) | EXTRA | remove from step 1 (Razorpay lives in Review) | MAJOR | 15 |
| | A21 summary: items mini-list with delete + Qty dropdown | DIFF | summary on checkout starts `display:none`; show items with qty + delete | MAJOR | 45 |
| | A22 coupon box | MISSING | render when couponsOn | MAJOR | 20 |
| | CTA "Proceed to Pay" vs ours "Continue" | DIFF | label "Continue to Review" (no Payment step) | CONFLICT | 5 |
| | offers tick (ours) | EXTRA | move to Review or keep; not in Figma | MINOR | 10 |
| checkout Payment | whole screen | CONFLICT | no step. Take UPI/Card logos row into Review "Payment Method" card | CONFLICT | 30 |
| order review | A5 step bar | DIFF | 2 steps, step 2 active | BLOCKER | (in above) |
| | A6 back button | MISSING | "← Back to delivery" | BLOCKER | 10 |
| | Delivery Address card with outlined "Edit Address" | DIFF | outline pill style | MINOR | 10 |
| | Items table (Product / Price / Quantity / Discounted Price) with stepper | DIFF | ours = list via bag-page.js; add table header + stepper; "Price" col only if real MRP | MAJOR | 60 |
| | Payment Method card with logo + "Edit Payment" | DIFF | add UPI/Card/RuPay logos; no Edit Payment (no step) | CONFLICT | 20 |
| | Offers & Benefits: A23 coupon-applied + free-ship card | MISSING | data slots; remove "Coming soon" badge, hide card when coupons off | MAJOR | 45 |
| | Important Information | OK | 4th bullet "Easy returns within 7 days" only if policy real | MINOR | 5 |
| | Summary: (3 items) + Edit Cart, coupon collapsible, Price Details, Total, saving pill, Place Order, assurance line, A24 4-icon row | DIFF | add coupon (couponsOn), assurance line, icon row (approved claims only) | MAJOR | 40 |
| | A47 Email for receipt | EXTRA (user rule) | keep; show only when account has no email | MINOR | 15 |
| order dashboard (/account/orders) | A3 crumb, heading | OK | – | – | 0 |
| | A38 search + A12 Sort by | MISSING | add search (order no / name) + sort | MAJOR | 60 |
| | A7 side menu | OK | – | – | 0 |
| | A26 order card ×N | DIFF | rebuild orders/list.php: ID, date \| items \| total, thumbs + "+N More Items", A25 status dot + date, View Details + Buy Again / Track Order | BLOCKER | 120 |
| | A37 pagination | MISSING | page by 10 | MAJOR | 45 |
| shopping bag | A3 crumb | MISSING | add Home > My Bag | MINOR | 10 |
| | heading "My Bag (3 items)" + Continue Shopping + lead line | OK | – | – | 0 |
| | A19 rows | OK | – | – | 0 |
| | A21 summary (Discount row, FREE) | DIFF | real data only; label "Proceed to Checkout" vs ours "Checkout" | MAJOR | 10 |
| | Secure Checkout block text | DIFF | "100% Secure Payments \| Easy Returns \| Order Tracking" vs ours "No payment is taken yet" (wrong now Razorpay is live) | MAJOR | 10 |
| | A22 coupon box under summary | MISSING | show when couponsOn | MAJOR | (A22) |
| | You May Also Like + Why section | OK | – | – | 0 |
| product page | crumb, gallery thumbs, NEW ARRIVAL chip, title, stars, price/MRP/%OFF, colour swatches, pincode, In Stock, Quantity stepper, Add To Cart, Add To Wishlist, 3 assurance icons, tabs + Highlights + image, You May Also Like | OK by grep | verify share icon (A18), "(125 available)" only if real stock | MINOR | 20 |
| New arrivals | crumb, A39 filters, heading + "Fresh Styles" badge, count, Sort, grid, A37 pagination | OK by grep | badge text = tagline, needs approval | MINOR | 10 |
| account dashboard | A41 hero | DIFF | add "Welcome to Pratyangi Fashions" | MINOR | 5 |
| | A40 stats | OK (3 tiles, no fake membership) | per-tile tint | MINOR | 15 |
| | Recent Orders + "View All Orders →" (ours "All orders") | DIFF | label + A27 row layout | MAJOR | 30 |
| | Wishlist strip (3 cards + View Wishlist) | MISSING on live (demo only) | render real wishlist (3) via wishlist.js | MAJOR | 45 |
| | Edit-details panel (ours) | EXTRA | keep (name/mobile/email linking) | – | 0 |
| Update Profile (photo dialog) | A31 | OK | text diff = real limits | – | 0 |
| Addresses | A15 cards with radio | DIFF | add radio = set default | MINOR | 20 |
| | card title "Delivery Address / Where should we deliver" vs ours "Saved Addresses" | DIFF | match Figma text | MINOR | 5 |
| Address dialog | A16 | not verified | open dialog code next build | MINOR | 30 |
| Wishlist | crumb, heading, A36 banner, "♡ 3 Items" + Sort, grid | OK | – | – | 0 |
| | A37 pagination | MISSING | add | MINOR | (A37) |
| Reviews | tabs Reviewed(n)/Pending(n), A32 cards | OK | Figma crumb says "Membership" = Figma bug | – | 0 |
| Edit / Delete Review | A33, A34, A30 | partly verified | check tag chips + photo tiles | MINOR | 30 |
| Logout | A30 confirm dialog | MISSING | add confirm (account.js) | MAJOR | 30 |
| Help & Support | A42 | OK by grep | real phone/email only; hide Live Chat if none | MINOR | 15 |
| Notifications | A43 | SKIP (no feed) | remove "Coming soon" badge | SKIP | 5 |
| membership | tiers, compare table, offers, FAQ | SKIP (feature not in code; live shows empty state) | remove "Coming soon" badge; or hide nav row | SKIP | 10 |
| About us | hero, Who We Are, Our Story, Vision/Mission, What Matters, Journal | MISSING page (no /about route) | new view using policy layout; Journal = SKIP (no blog) | BLOCKER | 120 |
| Payment (account) | A44 | CONFLICT | ours: "handled by Razorpay, no cards stored" empty state = correct | CONFLICT | 0 |
| Add card | – | SKIP (no saved cards) | – | SKIP | 0 |
| home (older PNG) | hero, category strip, 4 product rows, Loved by Customers, Try-on AI, Try-On Access, Exclusive Offers, Join, socials, Why, newsletter | not compared in detail (PNG too small, older) | Loved-by-customers/offers/try-on = fake unless real data | SKIP | 0 |

## No-Figma pages: reuse

| Page | Reuse |
|---|---|
| Order success (`orders/detail.php ?placed=1`) | A2 header, A4 heading, A28 timeline, A17-style item rows, A21 summary box, A8 primary + A9 secondary buttons, A24 assurance row, A45 footer |
| Order detail | A3 crumb (Home > My Account > My Orders > #no), A7 side menu (currently none: page uses `pf_doc`), A25 status dot, A28 timeline, A21 summary, A9 buttons, A6 back link (exists) |
| Login / Signup / Forgot | A2 header, A4 heading, A11 inputs, shared phone input (+91), A8 primary, A10 text links, A30 dialog style for OTP sheet, A45 footer |

## Totals
BLOCKER: 5 (2-step bar, back buttons ×2, order card rebuild, About us page). MAJOR: 16. Est. total ≈ 1,300 min ≈ **22 h** (shared fixes counted once).
Not done: CSS files not opened; address dialog, review edit, help, listing and product views checked by grep only; no mobile frames exist.
