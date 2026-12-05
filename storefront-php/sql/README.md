# SQL

Status: **not yet run anywhere.** Nothing in this folder has been applied to any database.

Apply in this order, to a fresh MySQL 8 database (utf8mb4), after review:

1. `001_phase1_accounts.sql` - `shop_customers`, `shop_sessions`, `shop_password_resets`, `shop_email_verifications`.
2. `002_rate_limits.sql` - `shop_rate_limits` (PHP-only request counters).

Later phases add numbered files after these (addresses, identities, orders, payments). A fresh database is used: nothing here is meant to be applied on top of the Node API's database.

Notes
- All times are UTC. The PHP connection runs `SET time_zone = '+00:00'`.
- Names of tables, columns, indexes and foreign keys follow the Node API's Prisma migration `20261017000000_init`.
- Tests use a throwaway database whose name ends in `_test` on a port other than 3306 (see `tests/lib/DbGuard.php`).

## Added later (PHP-only)
3. `003_mobile_otp.sql` - mobile one-time-code sign-in: `shop_customers.email` nullable, `mobile` (unique) and `contact_email` columns, and `shop_otp_codes`. Apply **once** (the ALTER is not repeatable). So far applied only to the throwaway `*_test` database by the tests; see `docs/API_CONTRACT.md` section 11.
4. `004_addresses.sql` - `shop_customer_addresses`.
5. `005_orders.sql` - `shop_orders`, `shop_order_items`, `shop_razorpay_orders` (online orders, stage B1; see `docs/API_CONTRACT.md` 11.4). Safe to run twice (`IF NOT EXISTS`); applied so far only to the throwaway `*_test` database.
6. `006_google_identities.sql` - Google sign-in identities.
7. `007_mail_events.sql` - `shop_mail_events`: one row per email event already sent (welcome, order emails), so each is sent once.
8. `008_consent_numbers.sql` - `shop_consent_log` (marketing consent per channel, with time, page and IP) and `shop_verified_numbers` (delivery numbers proved with a code).
9. `009_shipments.sql` - Delhivery shipment columns on `shop_orders` (awb unique, courier, shipment_status, attempts, error, claimed/tracked times). Safe to run twice (guarded ALTERs).
10. `010_terms_acceptance.sql` - `shop_terms_acceptance`: Terms / Privacy version, time, 18+ and client fingerprint accepted at sign-up. Safe to run twice.
11. `011_order_item_tax.sql` - `shop_order_items.tax_paise`: the GST inside each line (prices include GST, FIX3), for the CGST + SGST / IGST split. Safe to run twice.
18. `018_shipping.sql` - `shop_orders.shipping_paise` (delivery charge, inside total_paise) and Shiprocket `sr_order_id` / `sr_shipment_id`. Safe to run twice.
19. `019_shipment_events.sql` - `shop_orders.shipment_events` (p16: each delivery step's date from the ERP). Safe to run twice.
20. `020_newsletter.sql` - `newsletter_subscribers` (p23e: home page sign-ups, email + ip_hash + source). Safe to run twice.
21. `021_tryon_usage.sql` - `tryon_usage` (p26: one row per AI try-on: customer, sku, time, success, model, ms; no images). Safe to run twice.
22. `022_erp_cancel.sql` - `shop_orders.erp_cancel` + `erp_cancel_attempts` (p28: release the ERP's reserved stock when a paid order is refunded). Safe to run twice.
24. `024_notify_mobile.sql` - `shop_stock_alerts.email` optional + `mobile` (v54g: Notify me by email or mobile; SMS later). Safe to run twice.
25. `025_cod.sql` - `shop_orders.cod_fee_paise` (COD-1: the COD fee inside total_paise). Safe to run twice.
26. `026_review_moderation.sql` - `shop_reviews.moderated_by` / `moderated_at` / `reject_reason` (REV-1: the admin moderation page). Needs 014. Safe to run twice.
