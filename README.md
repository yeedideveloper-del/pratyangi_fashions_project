# Pratyangi Fashions — Storefront

The online saree shop for Pratyangi Fashions: catalogue, sign-in, bag, checkout and orders.
A plain-PHP storefront that reads products and stock from the Pratyangi ERP and takes payment through Razorpay.

## Live links
- Storefront: https://pratyangi.com
- Staging: https://test.pratyangi.com

## Related repos
- ERP: https://github.com/yeedideveloper-del/pratyangi_erp
- Licence portal: https://github.com/yeedideveloper-del/pratyangi_licence

## Tech stack
- PHP 8.3 target (code stays 8.2-compatible), no framework, no Composer, no build step
- MySQL 8 (utf8mb4) through PDO, prepared statements only
- Plain JavaScript and CSS in `storefront-php/public/assets/`
- Integrations: Pratyangi ERP (catalogue, stock, orders), Razorpay, SMTP mail, DLT SMS gateway, Shiprocket
- Tests: plain PHP scripts in `storefront-php/tests/` (exit code 0 = pass), browser tests in headless Chrome

## Folder structure
- `storefront-php/app/` — all application code
- `storefront-php/public/` — web root; `index.php` is the only entry point
- `storefront-php/sql/` — schema and numbered migrations
- `storefront-php/tests/` — test scripts and local fakes (ERP, SMS, SMTP, Razorpay)
- `storefront-php/tools/` — build, deploy, cron and check scripts
- `storefront-php/docs/` — API contract, deploy notes, audits
- `live-figma-screens/` — design reference screenshots

## Local setup
1. PHP 8.2 or newer CLI, MySQL 8.
2. Create an empty utf8mb4 database and import `storefront-php/sql/ALL_IN_ORDER.sql` (order is described in `storefront-php/sql/README.md`).
3. Copy `storefront-php/config.example.php` to `config.local.php` (git-ignored) and fill in your own values.
4. Run checks: `powershell -File storefront-php\tools\check.ps1`. Database tests need a throwaway MySQL via `tools\run_db.ps1`.

## Deploy
Build once with `tools\build_deploy.ps1` (staging + live zips with `public/version.txt`) → deploy to staging (https://test.pratyangi.com) and check `/server-check` → test on a phone → deploy the same version to live (https://pratyangi.com).
Details: [`storefront-php/docs/DEPLOY_STAGING.md`](storefront-php/docs/DEPLOY_STAGING.md).

## Security
Secrets are never committed. Copy one of these examples and keep the real file off Git:
- `storefront-php/config.example.php` (local)
- `storefront-php/config.staging.example.php` (staging)
- `storefront-php/config.live.example.php` (live)

## Business address
Madhapur
