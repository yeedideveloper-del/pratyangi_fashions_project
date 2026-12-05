# Plan: COD, reviews, back-in-stock (PLAN-COD-REV, 25 Nov 2026, read only)

Nothing was changed. Live = v58. ERP = `E:\Testing fashion store\superadmin.pratyangi.com\public` (read only).

## A. Reviews

### 1. What exists (real, behind `REVIEWS_ENABLED`, default false on live/staging/example)
| Part | File | Real or demo |
|---|---|---|
| Table `shop_reviews`: 1 per order item (unique `order_item_id`), stars 1-5, text ≤500, status pending/approved/rejected | sql/014_reviews.sql | real |
| Delivered + owner check, save (edit goes back to pending), delete own, account list, approved list + count + average | app/Reviews/ReviewRepo.php | real |
| API `POST /reviews`, `DELETE /reviews/:id` | app/App.php:704-722 | real |
| Account pages `/account/reviews`, `/account/reviews/edit` (product photo from the ERP, `photos => 0`) | app/Web/ReviewPages.php, Views/account reviews + review_edit | real |
| Product page stars + "Customer Reviews" block, shown only when approved count > 0 | app/Views/catalog/product.php (SF32), CatalogPages.php:42-52 (a failure = no block) | real |
| Privacy delete removes the customer's reviews | app/Auth/PrivacyService.php:94-96 | real |
| Tests | tests/db_reviews_test.php | real |
| Mock reviews / pending reviews | app/Demo/DemoData.php:118-160, DemoPages `/account/reviews*` | DEMO_UI only (staging); real ReviewPages win when REVIEWS_ENABLED (App.php:487) |

Delivered check = shop `shop_orders.shipment_status = 'delivered'`, set by the status sync from the ERP "Delivered" label (cron `syncRecentOrders`, SMS-FIX-1). So it works only once the cron runs on live.

### 2. Missing
- Moderation: none. Approval = a hand-written SQL update. The ERP cannot see `shop_reviews` (different database). **Size M.**
- Review photos: none (column, upload, display). **Size L** (uploads folder, resizing, moderation of images). Recommend no for v1.
- Rating on listing cards: none. **Size S** (one grouped query per listing, cached with the catalogue).
- schema.org: no `ld+json` anywhere in app/. Add `Product` + `aggregateRating` only when approved count > 0. **Size S.**
- Delivered check, submit form, 1 per item: already done.
- Live switch: run sql/014 on live, set REVIEWS_ENABLED=true. **Size S.**

Files: app/App.php (moderation route), new admin page or ERP page (decision 1), app/Views/catalog/listing.php + CatalogPages.php (stars), app/Views/catalog/product.php (ld+json).

## B. COD

Correction: COD is NOT built. What exists: gift guard `PaymentService::assertMethodAllowed` (PaymentService.php:92-98, gift + COD = 422), `ORDER_OTP=cod` mode in NumberVerification.php:26-29 (fresh OTP before a COD order), `payment_method` column (sql/005, default RAZORPAY), StoredOrder.php:111 maps to COD, ERP order_create accepts `payment_status=COD` (ERP app/online_fulfillment.php:22). App.php:736: "There is no cash-on-delivery route".

### 3. Switch location
- ERP: a `settings` row `cod_enabled` (ERP `setting()` in app/bootstrap.php:85, same table as `shipping_rates`), toggled on ERP public/shipping_settings.php (already the shop's delivery settings page, audit logged).
- Exposed by the endpoint the shop already calls: ERP public/api/shipping_rates.php adds `cod: {enabled, maxOrder, fee}` to its JSON (ERP app/shipping_rates.php `shipping_rates_handle`).
- Shop: ErpClient::shippingRates (ErpClient.php:109) already fetches and caches it with the catalogue; Shipping\Rates::clean reads `cod`. Missing key, bad value, ERP down, no cache = COD off.
- Plus a shop kill switch `COD_ENABLED` (config, default false) so live cannot turn on before the code is deployed and tested. **Size S.**

### 4. Checkout changes (Size L)
- Payment step (Views/shop/checkout.php, step 2): a COD radio, shown only when switch on, not gift, under max, pincode COD-serviceable. Server re-checks all of them (never trust the form).
- New route `POST /checkout/cod` (PaymentController): same pricing/coupon/idempotency as `PaymentService::start` (:111), then `assertMethodAllowed('COD', isGift)`, OTP proof (`NumberVerification::assertForOrder`), save order with `payment_method='COD'`, call ErpClient::createOrder with `paymentStatus='COD'` right away (no Razorpay), status PLACED. ERP down = honest error, no order (or the existing retry path; decision 8).
- Receipt/confirmation email + order page: "Cash on delivery: pay Rs X at delivery" instead of "Paid". Files: app/Mail/EventTemplates.php, Views/shop order pages, app/Orders/OrderCard.php, Invoice.php.
- `PF_ORDER_PLACED` text says nothing about payment, fits COD.
- My Orders: list uses `findPaidByOrderNo` (App.php:649) and paid-only queries; COD orders must be included.
- Policy pages (PolicyPages.php:129, :207) and help FAQ say COD unavailable: change text when on.
- `PF_OUT_DELIVERY` ("keep Rs X ready if COD") could be sent again for COD orders only.

### 5. ERP gaps
- Order API: accepts `payment_status=COD` (good). No COD amount / fee field; fee would need an order line or `shipping_amount`.
- Shiprocket booking: the ERP does not book via API; staff book in the Shiprocket panel and the webhook moves status. Staff must pick COD + amount there by hand: risk of a COD order booked as Prepaid. The shop's own booker (ShiprocketHttpClient.php:69) hard-codes `payment_method => 'Prepaid'` and serviceability uses `cod=0` (:9, PincodeCheck.php:49 needs `prepaid`).
- ERP order list / dispatch page: no clear "COD: collect Rs X" banner (online_dispatch.php:8 shows "Order Amount" only).
- Invoice: online_orders.php:18 offers the invoice only for PAID/REFUNDED, so a COD order has no invoice until someone marks it paid. No step marks COD as PAID on delivery (webhook DELIVERED does not touch payment_status).
- RTO: ERP shiprocket_webhook maps no RTO status (audit section 3/4: "status not mapped" = ignored). Returned COD parcels stay DISPATCHED.
- Remittance: nothing records Shiprocket COD remittance.

Files ERP: app/shipping_rates.php, public/shipping_settings.php, public/online_dispatch.php, public/online_orders.php, app/shiprocket_webhook.php (DELIVERED → payment PAID for COD, RTO mapping), public/online_invoice.php.

### 6. COD confirm
PF_COD_CONFIRM ("Reply or call to confirm") cannot be used: nothing reads replies. The OTP plan fits with no new code path: `ORDER_OTP=cod` already means "fresh code before every COD order" (NumberVerification::required), the code goes by PF_OTP_V2 to the delivery number, purpose `order_number`, valid 15 min (PROOF_SECONDS). Missing: the COD route must call `assertForOrder` (today only the Razorpay start calls it). Needs SMS_ENABLED=true + SMS_MODE=http on live, else COD must stay off (SMS off = no proof). **Size S.**

### 7. Refund / cancel / RTO risks (current code assumes Razorpay)
- **Biggest:** the recovery job / PAYMENT_EXPIRED (StoredOrder.php:17, PaymentService::recover :292) treats an order with no captured payment as unpaid and expires it after 30 min. A COD order must be created already PLACED and excluded from every Razorpay query, or it gets expired.
- Cancel: the only cancel path is the Razorpay `refund.processed` webhook (PaymentService::webhook :343 → tryErpCancel). A COD cancel has no payment to refund, so no shop path cancels it; staff cancel in the ERP, the shop learns it only from status sync. PF_CANCEL_REFUND must never go for COD (amount = refund entity, none exists); PF_CANCEL_NOPAY becomes the right template for a cancelled COD order.
- autoRefund (:516, out-of-stock): would call Razorpay refund on a COD order. Must skip COD (just cancel + tell the customer).
- Returns after delivery: refund money has no Razorpay payment to refund; needs bank/UPI details by hand.
- RTO: no status, no SMS, no stock back automatically (ERP gap above).
- Invoice/receipt code (ReceiptCode, Invoice) labelled "paid"; wrong for COD until delivered.

## C. Back-in-stock

### 8. State
- Email: LIVE. Sign-up `POST` (App.php:625) for email or mobile; CatalogCache refresh calls `BackInStock::onRefresh` (App.php:156), max 20 emails per refresh, `notified_at` set; admin list App.php:638. No config flag.
- Mobile: sign-ups are stored (sql/024 adds `mobile`, unique mobile+sku+colour) but never sent: BackInStock.php:67-68 selects `email IS NOT NULL` only. No template `PF_BACK_IN_STOCK` in SmsTemplates.php.
- Needed once a DLT ID exists (**Size S**): add text + ID in app/Sms/SmsTemplates.php; in onRefresh also pick mobile rows and send through `App::guardedSms` (Http only, 3 tries, once per alert id, key `sms_bis:<id>`); mark `notified_at` only after success; SMS_STATUS_SINCE not needed (new sign-ups only); test with the fake provider (tests/fake_sms). Text must fit DLT (product name + short link; a {#var#} max length applies).

## Decisions for you
1. Review moderation where: storefront admin page (same admin key as stock alerts, App.php:638, size M) or ERP page (needs an ERP→shop API, size L)?
2. Review photos: yes or no for v1?
3. Stars on listing cards: yes or no?
4. When to switch REVIEWS_ENABLED on live (needs sql/014 + the status cron running)?
5. COD max order value (Rs)?
6. COD pincode check: ask Shiprocket serviceability with cod=1 per pincode (adds a call at checkout), or allow every serviceable pincode?
7. COD fee: none, or Rs X (shown as its own line; ERP has no fee field)?
8. ERP down at COD checkout: refuse the order, or save and retry like paid orders?
9. COD confirm: OTP every COD order (`ORDER_OTP=cod`), or only for a new number (`new_number`)?
10. Who books COD at Shiprocket: staff in the panel (today) or the shop booker (needs COD support)?
11. COD invoice: issue at dispatch or only after delivery (payment collected)?
12. Refund for a returned COD order: bank/UPI by hand: who collects the details, and what does the site say?
13. RTO policy: restock only, or also block COD for that customer after N RTOs?
14. Send PF_CANCEL_NOPAY for a cancelled COD order?
15. Back-in-stock SMS text to file with DLT (product name + link)?

## Sizes
| Part | Size |
|---|---|
| Reviews: moderation (storefront) + listing stars + ld+json + go-live | M |
| Reviews: photos | L |
| COD switch (ERP setting + shipping_rates JSON + shop cache + kill switch) | S |
| COD checkout + order flow + texts + My Orders | L |
| COD ERP gaps (dispatch banner, invoice, DELIVERED→PAID, RTO map) | M |
| COD confirm by OTP | S |
| COD cancel/refund/RTO fixes in shop | M |
| Back-in-stock SMS | S (after DLT) |

## Risks
- A COD order touching any Razorpay path (expiry, autoRefund, cancel SMS) = wrong cancel or a refund attempt. Every Razorpay query must filter `payment_method = 'RAZORPAY'`; test each.
- Staff book a COD parcel as Prepaid at Shiprocket = money not collected.
- COD on with SMS off = no OTP proof: COD must require SMS_ENABLED.
- Reviews depend on the status cron; without it no order ever reaches 'delivered'.
- Not checked: Shiprocket COD remittance, ERP printed packing slip/label (labels.css, label_reprint.php not read), live config values.
