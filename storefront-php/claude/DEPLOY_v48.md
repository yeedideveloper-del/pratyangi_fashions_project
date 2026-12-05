# Deploy v48 (built 2026-11-15; shop zips re-packed with forward-slash paths)

Files in `dist\` (SHA256 in `dist\v48_SHA256.txt`):
- `pratyangi-live_v48.zip` (shop, live .htaccess = v47 live)
- `pratyangi-staging_v48.zip` (shop, staging .htaccess = v47 staging)
- `superadmin-erp_v48.zip` (ERP code only, unzip into the superadmin web folder: `.htaccess`, `index.php`, `app/`, `public/`, `sql/`; no config.php, keys, uploads, storage, logs, tests)

SHA256:
- `d35b9fedd1bb89001f1825457cb6e592324e779ad09966133d1eb7de7b626585` pratyangi-live_v48.zip
- `28c60128a75d0f300fc048432e3aa034acd38c309e433c57e54a8d8032a1427f` pratyangi-staging_v48.zip
- `e2f5e645a00ec6c499ce18893cc3056904eddf22b2e925b0f2c0781358578f35` superadmin-erp_v48.zip

## 0. Backup first
Full backup of both databases and both web folders (shop + superadmin). Keep the v47 zips.

## 1. Storefront SQL (in this order, once each)
1. `sql/017_back_in_stock.sql`
2. `sql/018_shipping.sql`
3. `sql/019_shipment_events.sql`

## 2. ERP SQL (in this order, once each; skip any already run on live)
1. `sql/migration_v2_3_coupons.sql`
2. `sql/migration_v2_4_stock_adjust.sql`
3. `sql/migration_v2_5_size_guide.sql`
4. `sql/migration_v2_6_shipping.sql`
5. `sql/migration_v2_7_web_categories.sql`
6. `sql/migration_v2_8_order_status.sql`

## 3. New config keys (names only; values in the server config, never in git)
Storefront `config.local.php`: `SHIPPING_FLAT`, `FREE_SHIPPING_MIN`, `SHIPROCKET_EMAIL`, `SHIPROCKET_PASSWORD`, `SHIPROCKET_PICKUP`, `SHIPROCKET_PICKUP_PIN`.
Existing key, new meaning: `AI_TRYON_ENABLED` = `false` now HIDES the try-on sections on home (keep `false`).
ERP `config.php`: `SHIPROCKET_WEBHOOK_TOKEN`.

## 4. Manual steps
- ERP Locations: tick "online fulfilment" on SHOWROOM only if it should ship online orders (MAIN-GDN stays ticked).
- Shiprocket panel > Settings > Webhooks: URL `https://superadmin.pratyangi.com/api/shiprocket_webhook.php`, header `x-api-key` = the `SHIPROCKET_WEBHOOK_TOKEN` value.
- SMS: DLT sender id + approved template id/text in the storefront SMS keys before turning SMS on.
- After upload: open `/server-check` (set/not set only), place one test order on staging.

## 5. Rollback
1. Upload `pratyangi-live_v47.zip` (staging: `pratyangi-staging_v47.zip`; ERP: the step-0 superadmin folder copy) over the folder.
2. Restore the database backup from step 0 (the new tables/columns are unused by v47, so code rollback alone is usually enough).
