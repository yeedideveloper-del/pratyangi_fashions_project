# Deploy v56 (SMS-FIX-1/2), staging first, then live

v56 = v55 + SMS-FIX-1/2: the cron pulls the ERP order status, PF_SHIPPED / PF_DELIVERED are sent from the cron, a failed send is retried, PF_OUT_DELIVERY is stopped, there is an SMS_STATUS_SINCE cutoff, and the job has --dry-run.
No database change (pratyangi-v56_update.sql is only `SELECT 1;`).

| | Staging (test.pratyangi.com) | Live (pratyangi.com) |
|---|---|---|
| Zip | dist\pratyangi-staging_v56.zip | dist\pratyangi-live_v56.zip |
| App folder | /home2/pimfi131/pratyangi-testing | /home2/pimfi131/pratyangi-live |
| Settings file | /home2/pimfi131/pratyangi-testing/config.local.php | /home2/pimfi131/pratyangi-live/config.local.php |
| PHP (cPanel) | /opt/cpanel/ea-php83/root/usr/bin/php | same |

SHA256 of both zips: dist\v56_SHA256.txt. Each zip already holds its own public/.htaccess and public/version.txt (first line v56).

## Files

Normal way: upload the zip into the app folder and Extract (overwrite), then delete the zip.
Changed since v55 (if you prefer to replace files by hand on STAGING, which already runs v55):
- app/App.php
- app/Config.php
- tools/shipments_job.php
- config.live.example.php (template only; the server reads config.local.php)
- public/version.txt (v56)

LIVE still runs v54h2, so live needs the WHOLE v56 zip (it also carries every v55 change; see DEPLOY_LIST.md).

## 1. Staging

1. Upload `pratyangi-staging_v56.zip` to `/home2/pimfi131/pratyangi-testing/`, Extract, delete the zip.
2. Edit `/home2/pimfi131/pratyangi-testing/config.local.php` and add one line (value = deploy day, YYYY-MM-DD):
   `'SMS_STATUS_SINCE' => '2026-11-25',`
   Keep SMS_ENABLED / SMS_MODE as they are on staging. Only `SMS_MODE => 'http'` with SMS_ENABLED true sends real SMS.
3. Open `https://test.pratyangi.com/server-check` and confirm it shows v56.
4. Dry run (cPanel > Terminal). It only reads: no SMS, no database write, no phone numbers.
   `/opt/cpanel/ea-php83/root/usr/bin/php /home2/pimfi131/pratyangi-testing/tools/shipments_job.php --dry-run`
   Each line: order | ERP status | would send | already sent. Check that no old order says "would send: PF_SHIPPED / PF_DELIVERED".
5. Cron (cPanel > Cron Jobs, every 15 minutes):
   `*/15 * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home2/pimfi131/pratyangi-testing/tools/shipments_job.php >> /home2/pimfi131/pratyangi-testing/storage/logs/shipments_job.log 2>&1`
6. After 15 minutes, read the last lines of that log: `order status checked: N, sms sent: N, errors: N`.

## 2. Live (only after staging is OK)

1. Upload `pratyangi-live_v56.zip` to `/home2/pimfi131/pratyangi-live/`, Extract, delete the zip.
2. Edit `/home2/pimfi131/pratyangi-live/config.local.php`:
   - add `'SMS_STATUS_SINCE' => 'YYYY-MM-DD',` set to the live deploy day;
   - for real SMS, SMS_ENABLED must be 'true' and SMS_MODE 'http' (with the provider keys).
   Without SMS_STATUS_SINCE, no shipped/delivered SMS is sent at all.
3. Open `https://pratyangi.com/server-check`: v56.
4. Dry run:
   `/opt/cpanel/ea-php83/root/usr/bin/php /home2/pimfi131/pratyangi-live/tools/shipments_job.php --dry-run`
5. Cron, every 15 minutes:
   `*/15 * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home2/pimfi131/pratyangi-live/tools/shipments_job.php >> /home2/pimfi131/pratyangi-live/storage/logs/shipments_job.log 2>&1`
6. Check the log after the first run, as on staging.

## Roll back

Extract the previous zip (staging v55 / live v54h2) again, and remove the cron job. The SMS_STATUS_SINCE line can stay; older versions ignore it.
