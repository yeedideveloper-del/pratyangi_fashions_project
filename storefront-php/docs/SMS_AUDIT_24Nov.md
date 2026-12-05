# SMS audit (SMS-AUDIT-1, 24 Nov 2026), read only

Nothing was changed, no SMS was sent, and no external API was called. `config.local.php`, `storage/` and every `*.log` file were not opened (CLAUDE.md forbids them, and the live logs are not on this machine).

## 1. Templates: 16 (app/Sms/SmsTemplates.php:16-31 text, :36-41 DLT IDs)

| Template | DLT ID (last 4) | Variables |
|---|---|---|
| PF_OTP_V2 | 6115 | v |
| PF_CUSTOMER_ACCOUNT_CREATED_v2 | 7889 | name |
| PF_PWD_CHANGED | 5887 | datetime, phone |
| PF_ORDER_PLACED | 6444 | order, amount |
| PF_PAY_FAILED | 9537 | order, amount |
| PF_SHIPPED | 8684 | order, courier, awb |
| PF_OUT_DELIVERY | 2432 | order, amount |
| PF_DELIVERED | 8919 | order |
| PF_CANCEL_REFUND | 5227 | order, amount |
| PF_CANCEL_NOPAY | 1110 | order |
| PF_REFUND | 5954 | amount, order |
| PF_RETURN_RECEIVED | 5307 | ret, order |
| PF_RETURN_PICKUP | 5095 | ret, order, date |
| PF_RETURN_REJECTED | 2539 | ret, order, phone |
| PF_COD_CONFIRM | 6396 | order, amount |
| PF_INVOICE | 2758 | amount, code |

## 2. Senders

Common gate for every order SMS: `App::orderSms` (app/App.php:1057-1071). It returns if `SMS_ENABLED` is false or the gateway is not `HttpSmsGateway` (:1059). It claims `shop_mail_events` (key `sms_<x>:<order>`) BEFORE sending (:1063), so a failed send is never retried. The phone comes from `shipTo['phone']`. A `try/catch` logs and swallows every error (:1068-1069). There is no consent or notify_mobile check.

| Template | Sender file:line | Trigger | Skip conditions | Fires on live | Why |
|---|---|---|---|---|---|
| PF_OTP_V2 | app/Sms/HttpSmsGateway.php:38 (`sendOtp`) | sign-in / sign-up / number check asks for an OTP | gateway must be Http (Log gateway writes a file, nothing sent); provider errors → SmsException to the caller | UNSURE | needs SMS_ENABLED=true + SMS_MODE=http on live (not visible) |
| PF_CUSTOMER_ACCOUNT_CREATED_v2 | app/Auth/OtpService.php:312 (`welcomeSms`) | account created | gateway not Http (:306); claim `sms_welcome:<id>` (:309); try/catch swallows (:314) | UNSURE | same config dependency |
| PF_ORDER_PLACED | app/App.php:953 | Razorpay "paid and placed" hook | orderSms gate; claim `sms_order_placed:<order>` | UNSURE | same |
| PF_PAY_FAILED | app/App.php:958 | Razorpay payment failed | orderSms gate; claim per payment id | UNSURE | same |
| PF_REFUND | app/App.php:998 (`autoRefundMessages`) | automatic refund of a paid order the ERP could not fill (out of stock) | orderSms gate; claim `sms_refund_oos:<order>` | UNSURE | same; other refunds have no SMS (App.php:959 "no DLT refund template") |
| PF_SHIPPED | app/App.php:1102 (`trackOrder`) | ERP `status_label` = "Shipped" (ERP DISPATCHED) seen when the customer OPENS My Orders / order detail | trackOrder skips: not ErpClient, shipment_status in creating/failed/review/delivered/cancelled, tracked < 60 s ago (:1080); ERP error (:1106); then the orderSms gate; claim `sms_shipped:<order>` | NO (not on its own) | only runs on a customer page view; nothing pushes the ERP status (section 4) |
| PF_SHIPPED (2nd) | app/Shipping/Shipments.php:217 via `poll()` | storefront Shiprocket poll moves to `shipped` | `ShiprocketHttpClient::track()` returns `[]` (app/Shipping/ShiprocketHttpClient.php:101-104), so poll never changes a status | NO | dead path |
| PF_OUT_DELIVERY | app/App.php:1102 | ERP label "Out for delivery", on a page view | same as PF_SHIPPED; Shipments NOTIFY has null for `out` (Shipments.php:27 says it is never sent because the text asks for cash) but App.php still sends it with the order amount | NO (page view only) | inconsistent with the Shipments rule |
| PF_DELIVERED | app/App.php:1102, Shipments.php:217 | ERP label "Delivered", on a page view | same as PF_SHIPPED | NO (page view only) | same cause |
| PF_PWD_CHANGED | none | | | NOT WIRED | |
| PF_CANCEL_REFUND | none | | | NOT WIRED | |
| PF_CANCEL_NOPAY | none | | | NOT WIRED | |
| PF_RETURN_RECEIVED | none | | | NOT WIRED | |
| PF_RETURN_PICKUP | none | | | NOT WIRED | |
| PF_RETURN_REJECTED | none | | | NOT WIRED | |
| PF_COD_CONFIRM | none | | | NOT WIRED | COD is off |
| PF_INVOICE | none | | | NOT WIRED | |

Wired: 9 of 16 (OTP, account created, order placed, pay failed, refund, shipped, out for delivery, delivered). Not wired: 7.

## 3. Status names and the NOTIFY map

app/Shipping/Shipments.php:28, exactly as written:
`'packed'`, `'shipped'`, `'out'`, `'delivered'`, `'rto'` (lower case, no spaces). The lookup is `self::NOTIFY[$status]` (:198) on the storefront's own step names. There is no strtoupper/trim at that point, because the status comes from `ShippingClient::track()`, which is a stub returning `[]`.

The live path is different: the ERP maps Shiprocket and the storefront maps the ERP label.
- ERP `app/shiprocket_webhook.php:8-12` reads the TEXT `current_status` (fallback `shipment_status`), `strtoupper(trim())`. AWB ASSIGNED / PICKUP SCHEDULED / PICKED UP / SHIPPED / IN TRANSIT / REACHED (AT) DESTINATION HUB → DISPATCHED; OUT FOR DELIVERY → OUT_FOR_DELIVERY; DELIVERED → DELIVERED. The numeric `current_status_id` is NOT read.
- ERP `app/order_status_api.php:220` maps DISPATCHED → "Shipped", OUT_FOR_DELIVERY → "Out for delivery", DELIVERED → "Delivered".
- Storefront `app/App.php:1074` ERP_STEPS: `'Packed'`, `'Shipped'`, `'Out for delivery'`, `'Delivered'`, `'Cancelled'`. These match the ERP labels exactly (same case and spaces).

Mismatch: none in names. Source of the Shiprocket names: the comment and regex in ERP shiprocket_webhook.php:3 and :11.

## 4. Webhook path (ERP, not the storefront)

The storefront has NO Shiprocket webhook route; its only webhook is Razorpay (app/App.php:770). Shiprocket calls the ERP at `public/api/courier_status.php` → `public/api/shiprocket_webhook.php` → `app/shiprocket_webhook.php`. Early returns:
- :28 bad/missing token (answers 200 "ignored")
- :29 empty body (panel Test ping)
- :31 not JSON
- :37 unknown order
- :38 status not mapped
- :41 out for delivery but the order is not DISPATCHED
- :47 already DISPATCHED/DELIVERED/... ("already")
- :48 no AWB
- :51 AWB saved but the order is not packed
- :58 delivered but not DISPATCHED

The ERP webhook sends NO SMS and does not call the storefront (no STOREFRONT_URL / notify call in that file). SMS can only start in the storefront.

## 5. Evidence for 23 Nov

Not read: logs are forbidden here and live logs are not on this machine. Where to look on live (owner):
- ERP: `courier_webhook.log` (one line per hit: time, order_id, awb, status, HTTP, result); it is written at ERP app/shiprocket_webhook.php:20. A line with result `shipped` proves the webhook worked.
- Shop DB: `SELECT event_key FROM shop_mail_events WHERE event_key LIKE 'sms\_shipped:%'`. No row for the order = PF_SHIPPED was never attempted.
- Shop logs, channel `sms`: "order sms sent" / "order sms failed" (App.php:1067/1069).

## 6. Live gateway

app/App.php:266-267: `HttpSmsGateway` when SMS is on and `SMS_MODE` = `http`; otherwise `LogSmsGateway`. app/Config.php:474: `SMS_ENABLED`. Config.php:540: `SMS_MODE` defaults to `http` in production when SMS_ENABLED is true. config.live.example.php:42 has `'SMS_ENABLED' => 'false'` and :46 `'SMS_MODE' => 'http'`. To send for real you need SMS_ENABLED = 'true' and SMS_MODE = 'http' (plus SMS_API_URL / USERNAME / APIKEY / SENDER_ID). The live value was not checked.

## 7. Root cause: PF_SHIPPED not sent on 23 Nov

Best cause: nothing tells the storefront about the ERP's DISPATCHED.
- The Shiprocket webhook only updates the ERP (ERP app/shiprocket_webhook.php, no storefront call).
- The storefront's own poll is a stub (ShiprocketHttpClient.php:101-104 returns `[]`).
- The only working sender is `App::trackOrder` (App.php:1102), which runs only when the signed-in customer opens My Orders or the order page (ShopPages.php:312, closure at App.php:200).

So the SMS waits until the customer visits. Second possible cause, not checked: SMS_ENABLED is false on live (the example ships 'false'). Then even a visit sends nothing (App.php:1059).

PF_DELIVERED has the same cause: YES.

Smallest fix (not applied): in `tools/shipments_job.php` (cron), run the existing `trackOrder` for paid orders whose shipment_status is not delivered or cancelled. Or have the ERP webhook ping the storefront with the existing STOREFRONT_URL + notify key so it runs trackOrder for that order. Also: claim after a successful send, not before (App.php:1063), so a provider error can be retried.

## Fixed (SMS-FIX-1, 24 Nov 2026, local only, NOT deployed)

- **No session was needed.** `App::trackOrder` takes a `StoredOrder` and only uses the DB and the ERP. New `App::syncOrderStatus(int $orderId)` (app/App.php:1094) loads the order and calls the same `trackOrder`, so page visits behave exactly as before.
- **Cron:** new `App::syncRecentOrders(100)` (app/App.php:1109) picks PLACED orders from the last 30 days whose shipment_status is not delivered/cancelled/rto, least recently checked first, at most 100. Each order runs in its own try/catch. It logs `order status sync {checked, sms_sent, errors}` on the `sms` channel (counts only, no phones). `tools/shipments_job.php:16` calls it first, before the Shiprocket part (which still exits when DELHIVERY_MODE is off).
- **Duplicate guard** (`orderSms`, app/App.php:1057-1091):
  - skip if `sms_<step>:<order>` exists;
  - take a try slot `…#try1..3` (none left = stop);
  - hold `sms_<step>:<order>` while sending and DELETE it if the gateway throws (app/App.php:1084), so the next run retries;
  - on the 3rd failure log `order sms gave up after 3 tries` once.
- **PF_OUT_DELIVERY** is no longer sent (app/App.php:1163-1166; the text asks for cash, orders are prepaid). The template stays in SmsTemplates.php.
- **LogSmsGateway::send** (app/Sms/LogSmsGateway.php:26) writes order texts with the phone masked, and `orderSms` accepts the log gateway, so tests run with no real SMS. Config already refuses SMS_MODE=log in production.
- **Test:** tests/db_sms_status_test.php 21/21 checks:
  - gateway fail, then retry → one PF_SHIPPED; no duplicate;
  - Out for delivery → no SMS; Delivered → one PF_DELIVERED;
  - 3 failed tries → stop and log once;
  - ERP down → counted as an error;
  - cron path with no session; phone masked.
- **cPanel cron (live, every 15 min; add it by hand):**
  `*/15 * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home2/pimfi131/pratyangi-live/tools/shipments_job.php >> /home2/pimfi131/pratyangi-live/storage/logs/shipments_job.log 2>&1`
- **Still needed on live:** SMS_ENABLED='true' and SMS_MODE='http' in config.local.php, or nothing is sent.

### Fixed, part 2 (SMS-FIX-2, 24 Nov 2026, local only, NOT deployed)

- **Sent-guard** (`orderSms`, app/App.php:1057-1059): only `HttpSmsGateway` with SMS_ENABLED=true reaches the claim and send code. With the Log gateway, any other gateway, or SMS off, it writes one masked log line (`order sms not sent (SMS off or log mode)`, phone `+91******1234`) and records nothing, so the next run with Http retries.
  - Before SMS-FIX-1: Http only, claimed before sending, a failure was never retried.
  - SMS-FIX-1: also accepted the Log gateway.
  - Now: Http only again, keeping the FIX-1 retry (3 tries).
  - `LogSmsGateway::send` from FIX-1 is removed, so that file is back to its pre-FIX-1 state.
- **Cutoff key `SMS_STATUS_SINCE`** (YYYY-MM-DD, IST; app/Config.php:118 + :477-482; config.live.example.php:49):
  - The shipped/delivered SMS goes out only when the step's date is on or after that day.
  - The date is the step's own date from the ERP history (`shop_orders.shipment_events`); if the ERP gives none, the order's `created_at` is used.
  - Key empty or missing: no status SMS at all, and `syncRecentOrders` logs the warning `SMS_STATUS_SINCE is not set`.
  - It applies to page visits too (app/App.php:1216-1220). Status and email still update.
- **Dry run:** `php tools/shipments_job.php --dry-run` (tools/shipments_job.php:15, `App::dryRunRecentOrders` app/App.php:1145). For the same orders the cron would check, it prints the order number, ERP status, the template it would send (or the reason not), and already-sent yes/no. It only reads: no DB write, no SMS, no email, no phones.
- **Test** tests/db_sms_status_test.php 32/32. The "sent" path uses the real HttpSmsGateway against the local fake provider (tests/fake_sms). Covered:
  - Log gateway → nothing recorded; SMS off → nothing recorded;
  - provider fail → retry; 3 tries then stop;
  - no duplicate; Out for delivery → no SMS; Delivered → one PF_DELIVERED;
  - a step dated before the cutoff → no SMS; missing key → nothing sent + warning;
  - dry run changes nothing (DB snapshot + provider calls compared).
- **Before switching the cron on in live:** set `SMS_STATUS_SINCE` to that day, run `--dry-run` once by hand, then add the cron line above.

### Wired (SMS-WIRE-1b, 24 Nov 2026, local only, NOT deployed)

- **PF_CANCEL_REFUND** (DLT text unchanged):
  - Trigger: Razorpay `refund.processed` only (`refund.created` is ignored). PaymentService::webhook calls the new `onRefundProcessed` hook; App::cancelRefundSms decides.
  - Amount: from the refund entity (`payload.refund.entity.amount`), never the order total.
  - It is sent only when all of these hold:
    1. The ERP has the order Cancelled: this webhook's ERP cancel answered cancelled or already (`erp-done`). A packed or dispatched order (`erp-manual`, a return) or nothing cancelled = no SMS, reason logged.
    2. The refund equals the amount paid. A partial refund = no SMS, logged.
    3. PF_REFUND (out-of-stock auto refund) was not sent.
    4. It is on or after SMS_STATUS_SINCE.
  - Sending: once per order (`sms_cancel_refund:<order>`), through the same `orderSms` guard (Http success only, 3 tries).
  - Retry: Razorpay does not resend a webhook we answered, so a provider failure is retried by the cron (`syncRecentOrders`, keys with `#try1` and no sent key) using the paid amount, which equals the refund because of rule 2. `--dry-run` shows it as `PF_CANCEL_REFUND (retry)`.
- **PF_CANCEL_NOPAY: NOT wired, on purpose.** No storefront path cancels an unpaid order. An unpaid checkout only becomes PAYMENT_EXPIRED after 30 min, is never shown as "cancelled", and can still be completed by a late capture (StoredOrder.php:17, PaymentService.php:224), so "No payment was taken" could be false.
- **Known gap:** if the ERP is down when the refund webhook arrives (ERP cancel = retry), no cancel SMS is sent, even after the recovery job cancels it later. The single-refund amount is not stored, so a later send could not prove it was the full amount.
- **Test:** tests/db_sms_status_test.php 48/48.

### SMS-WIRE-2 (24 Nov 2026, local only, NOT deployed): final state of all 16 templates

| Template | Wired | Trigger | Why not / notes |
|---|---|---|---|
| PF_OTP_V2 | yes | OTP request | |
| PF_CUSTOMER_ACCOUNT_CREATED_v2 | yes | account created | |
| PF_PWD_CHANGED | yes (WIRE-2) | forgot-password reset (AccountService::reset → onPasswordChanged → App::passwordChangedSms) | Only to a VERIFIED mobile; sent even without SMS_STATUS_SINCE (security alert); needs SHOP_PHONE (10 digits). Today the reset is the only path that changes a password; sign-up does not send it. |
| PF_ORDER_PLACED | yes | paid + placed | |
| PF_PAY_FAILED | yes | Razorpay payment failed | |
| PF_SHIPPED | yes (FIX-1) | ERP Shipped (cron / page view) | |
| PF_OUT_DELIVERY | no (stopped, FIX-1) | | The text asks for cash; every order is prepaid. |
| PF_DELIVERED | yes (FIX-1) | ERP Delivered | |
| PF_CANCEL_REFUND | yes (WIRE-1b) | Razorpay refund.processed, full refund, ERP cancelled | |
| PF_CANCEL_NOPAY | no | | No path cancels an unpaid order; a late capture could make "No payment was taken" false. |
| PF_REFUND | yes | automatic out-of-stock refund | |
| PF_RETURN_RECEIVED | no | (would be: return request created) | The text promises "We will update you within 48 hours": a staff promise no data backs. |
| PF_RETURN_PICKUP | no | (would be: return APPROVED) | {date} needs a pickup date; the ERP return status has none (return_no, reason, status, created_at only), and APPROVED does not mean a pickup is booked. |
| PF_RETURN_REJECTED | yes (WIRE-2) | cron: ERP return status REJECTED, delivered orders of the last 30 days | Once per return number; SMS_STATUS_SINCE checked against the return's request time (the ERP gives no rejection time); needs SHOP_PHONE. |
| PF_COD_CONFIRM | no | | No COD order path exists (COD is off; PaymentService::assertMethodAllowed is the only COD code), and the text says "Reply", which nothing reads. No COD_SMS_ENABLED key was added: nothing would use it. |
| PF_INVOICE | no | (would be: payment received) | The link /i?{code} opens the payment RECEIPT, which says "Not a tax invoice", while the text says "View your invoice". The real GST invoice needs a login. |

Both new senders use the same guard (`App::guardedSms`, the former orderSms body): sent only after HttpSmsGateway success, max 3 tries, the cron retries, nothing recorded in log mode or with SMS off. `--dry-run` lists `PF_PWD_CHANGED (retry)` and `<order> / <return no> | Return rejected | would send`. Test: tests/db_sms_wire2_test.php 19/19.

- Decision (24 Nov 2026): the return-rejected cron stays as is (asks the ERP for every delivered order of the last 30 days, up to 100 per run; order volume is low). Later: ERP list endpoint for rejected returns when orders > ~50/month.
