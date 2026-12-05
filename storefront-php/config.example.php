<?php
declare(strict_types=1);

/**
 * Settings template. Copy to config.local.php ABOVE the web root (the project folder), or point the PF_CONFIG
 * environment variable at your own file. config.local.php is git-ignored: never commit real values, never deploy this
 * file's placeholders as real ones.
 *
 * Every value below is a placeholder. An empty string counts as "not set".
 */
return [
    // production | development | test. Missing = production (Secure cookie, no mock ERP, no log mailer).
    'APP_ENV' => 'production',
    // true on a test site: every answer carries X-Robots-Tag: noindex so search engines stay away. Missing = false.
    'STAGING' => 'false',
    // true during a live deploy: every page shows "We'll be right back" (503). MAINTENANCE_ALLOW_IP = your own IPs (comma-separated) that still see the shop.
    'MAINTENANCE' => 'false',
    'MAINTENANCE_ALLOW_IP' => '',
    // Secret for /server-check?key=... (the server health page). At least 16 random characters. Empty = the page refuses every request.
    'SERVER_CHECK_KEY' => '',

    // MySQL 8
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_NAME' => 'REPLACE_ME',
    'DB_USER' => 'REPLACE_ME',
    'DB_PASS' => 'REPLACE_ME',

    // REQUIRED in production (start-up fails without it); development/test default to http://localhost:3000.
    // The website's address(es), comma separated, each just http(s)://host[:port]. Only these may call the API with cookies and make changes. The first is used in emailed links.
    'WEB_ORIGIN' => 'https://shop.example.com',
    'SESSION_DAYS' => '30',
    // Number of reverse proxies in front of PHP (1 behind most hosts), so rate limits see the visitor. 0 = none.
    'TRUST_PROXY' => '0',
    // error | warn | info | debug | silent
    'LOG_LEVEL' => 'info',
    // Directory for channel logs (app, error, auth, erp, orders, payment, mail, sms, cron). Default: storage/logs (created if missing).
    'LOG_DIR' => '',

    // Mail. MAIL_MODE=smtp sends through SMTP_HOST (needs app/Lib/src/*.php); with no SMTP_HOST there is no mailer
    // (reset/resend answer 503, signup reports verificationEmailSent=false). MAIL_MODE=log writes mail to MAIL_LOG_PATH
    // (default storage/logs/mail.log) and is refused when APP_ENV=production.
    // MAIL_MODE defaults to log outside production and smtp in production. Port 465 means SSL (SMTPS), 587 means STARTTLS.
    // MAIL_HOST / MAIL_PORT / MAIL_USER / MAIL_PASS are accepted as other names for SMTP_HOST / SMTP_PORT / SMTP_USER / SMTP_PASS.
    // SMS_API_KEY and SMS_TEMPLATE_ID are accepted as other names for SMS_APIKEY and SMS_OTP_TEMPLATE_ID.
    'MAIL_MODE' => 'smtp',
    'SMTP_HOST' => '',
    'SMTP_PORT' => '587',
    'SMTP_USER' => '',
    'SMTP_PASS' => '',
    // tls (STARTTLS, usual for port 587) | ssl (port 465) | none
    'SMTP_SECURE' => 'tls',
    'MAIL_FROM' => 'Pratyangi Fashions <no-reply@shop.example.com>',
    'SHOP_NAME' => 'Pratyangi Fashions',
    'MAIL_LOG_PATH' => '',

    // ERP. off = catalogue answers 503. http = the real ERP. mock = local fixture file, only with APP_ENV development or test.
    'ERP_MODE' => 'off',
    'ERP_BASE_URL' => '',
    // Two keys, from the ERP team: the catalogue key opens api/catalog_*.php, the order key opens api/order_create.php only. Each 32+ characters.
    // ERP_API_KEY is the older name of ERP_CATALOG_KEY and still works. The order key has no fall back to the catalogue key.
    'ERP_CATALOG_KEY' => '',
    // Needed when PAYMENTS_ENABLED=true and ERP_MODE=http.
    'ERP_ORDER_KEY' => '',
    'ERP_WAREHOUSE' => '',
    'ORDER_SOURCE' => 'LIVE', // EP3q: LIVE or STAGING (staging shop test orders get a TEST badge in the ERP and are never dispatched)
    // offer-else-retail | retail-only
    'ERP_PRICE_RULE' => 'offer-else-retail',
    // inclusive (ERP prices include GST; the GST inside is shown at checkout) | none
    'ERP_TAX_MODE' => 'inclusive',
    // 500 to 9000
    'ERP_TIMEOUT_MS' => '8000',
    // Optional: path of a CA certificate bundle for the ERP's https certificate.
    'ERP_CA_BUNDLE' => '',
    // Optional, ERP_MODE=mock only: fixture file (default tests/fixtures/mock_erp.json).
    'ERP_MOCK_FILE' => '',
    // SMS_ENABLED: false (default) = email only. Hides the Mobile OTP tabs and Add mobile, and the mobile routes answer 503 "Mobile sign-in coming soon"; first order needs a verified EMAIL.
    // Set true once the SMS template is approved: mobile sign-in, Add mobile, reset by mobile and the verified-mobile rule for a first order switch on.
    'SMS_ENABLED' => 'false',
    // ORDER_OTP: when an order needs a code sent to its delivery number (only while SMS_ENABLED is true): cod (default) = every cash-on-delivery order, always = every order, new_number = a number not verified yet, off = never.
    'ORDER_OTP' => 'cod',
    // Mobile OTP sign-in (PHP-only addition; apply sql/003_mobile_otp.sql first).
    // OTP_PEPPER: a long random secret (32+ characters) that keys the stored code hashes. REQUIRED in production; without it the two OTP routes answer 503.
    'OTP_PEPPER' => '',
    // log | http. log writes each code to SMS_LOG_PATH (default storage/logs/sms.log) and is refused in production. Default: log outside production, http in production.
    'SMS_MODE' => 'http',
    // http mode only, all required: the provider's https address (never taken from a request), account name, key, DLT sender id and template id.
    'SMS_API_URL' => '',
    'SMS_USERNAME' => '',
    'SMS_APIKEY' => '',
    'SMS_SENDER_ID' => '',
    'SMS_OTP_TEMPLATE_ID' => '',
    // The approved DLT template text; {#var#} is replaced by the code.
    'SMS_OTP_TEMPLATE_TEXT' => 'Your Pratyangi Fashions verification code is {#var#}. It is valid for 5 minutes.',
    'SMS_LOG_PATH' => '',
    // Online orders (stage B1; apply sql/005_orders.sql first). Both switches are OFF unless set to true.
    // PAYMENTS_ENABLED opens the payment routes; CHECKOUT_ENABLED lets customers start an order. Cash on delivery does not exist yet.
    'PAYMENTS_ENABLED' => 'false',
    'CHECKOUT_ENABLED' => 'false',
    // DEMO_UI: 'true' shows the mock preview screens (checkout steps 2 and 3, payment methods, membership, reviews) with made-up data. Allowed only with STAGING='true'; on a live site it is ignored and a warning is logged.
    'DEMO_UI' => 'false',
    // Razorpay TEST keys only (rzp_test_...). A live key (rzp_live_) stops start-up unless APP_ENV=production and RAZORPAY_ALLOW_LIVE=true.
    'RAZORPAY_KEY_ID' => '',
    'RAZORPAY_KEY_SECRET' => '',
    // SF4: the webhook secret from Razorpay Dashboard > Webhooks (test mode first). Empty = POST /api/v1/payments/razorpay/webhook refuses every call (503).
    'RAZORPAY_WEBHOOK_SECRET' => '',
    'RAZORPAY_ALLOW_LIVE' => 'false',
    // Leave empty for the real address (https://api.razorpay.com). 500 to 9000.
    'RAZORPAY_API_BASE_URL' => '',
    'RAZORPAY_TIMEOUT_MS' => '8000',
    // The shop's company details. They are printed in the footer of every page, on /contact and the policy pages, and at the bottom of the emails.
    // An empty one is simply not shown. SHOP_LEGAL_NAME empty = SHOP_NAME is used (for the copyright line too).
    'SHOP_LEGAL_NAME' => '',
    // Several lines are allowed (a new line becomes a line break).
    'SHOP_ADDRESS' => '',
    // 15 letters and digits.
    'SHOP_GSTIN' => '',
    'SHOP_PHONE' => '',
    'SHOP_SUPPORT_EMAIL' => '',
    // For example: Mon-Sat 10:00-18:00 IST
    'SHOP_HOURS' => '',
    'SHOP_SINCE_YEAR' => '', // founding year shown as "since <year>" in the footer; empty = hidden. Fill only once the owner confirms it.
    // SF5 data slots (empty / false = hidden)
    'SHOP_EMI_BADGE' => 'false',
    'SHOP_APP_STORE_URL' => '',
    'SHOP_PLAY_STORE_URL' => '',
    'SHIP_ETA_TEXT' => '',
    'RETURN_DAYS' => '',
    'SHIPPING_RETURNS_TEXT' => '',
    'RETURN_WINDOW_DAYS' => '7', // days after delivery in which a shopper may request a return (0 = no returns). Match the refund policy page.
    // Shiprocket (courier). Login email + password are secrets: put them only in config.local.php on the server. Both empty = no courier calls ("Ships across India").
    'SHIPROCKET_EMAIL' => '',
    'SHIPROCKET_PASSWORD' => '',
    'SHIPROCKET_PICKUP' => 'warehouse', // the pickup location name in the Shiprocket panel
    'SHIPROCKET_PICKUP_PIN' => '500081', // its pincode; empty = "Ships across India"
    'SHIPPING_FLAT' => '184', // rupees charged when the bag (after coupon) is below FREE_SHIPPING_MIN; 0 = always free
    'FREE_SHIPPING_MIN' => '2000', // rupees
    // The rotating top-bar messages, separated by |. A shipping or discount promise appears only if you write it here.
    'SHOP_ANNOUNCEMENTS' => 'Authentic Handlooms|Handwoven by master artisans|Help on WhatsApp',
    // Company identity number, 21 characters (for example U12345TG2020PTC123456). Shown in the footer, on /contact and in the emails.
    'SHOP_CIN' => '',
    // Shops & Establishments registration number. Shown on /contact only; empty = hidden.
    'SHOP_SE_REG' => '',
    // WhatsApp number as digits only, with the country code (919876543210). Makes the footer link and the /contact button (https://wa.me/<digits>).
    'SHOP_WHATSAPP' => '',
    // The Grievance Officer shown on /contact. Name and phone are optional; the block is hidden when the email is empty.
    'SHOP_GRIEVANCE_NAME' => '',
    // POL1: the policy pages. Every value is shown to shoppers; an empty one keeps its page marked DRAFT.
    'SHOP_GRIEVANCE_DESIGNATION' => '', // e.g. Grievance Officer / Director
    'DISPATCH_DAYS' => '1-3', // working days from payment to hand-over to the courier
    'DELIVERY_DAYS' => '3-7', // working days from dispatch to delivery
    'SHIPPING_CHARGE_TEXT' => '', // e.g. "Free delivery on all orders in India"
    'REFUND_DAYS' => '5-7', // working days for a refund to reach the original payment method
    'CHANGE_OF_MIND_RETURNS' => '', // yes | no: returns without a defect
    'EXCHANGE_ENABLED' => '', // yes | no
    'RETURN_PICKUP' => 'shiprocket', // who collects returns
    'RETURN_SHIPPING_PAYER_TEXT' => '', // e.g. "We pay for return pickup of damaged or wrong items; change-of-mind returns pay Rs. 150"
    'DAMAGE_REPORT_HOURS' => '48', // hours after delivery to report damage, with an unboxing video
    'NON_RETURNABLE_TEXT' => '', // e.g. "customised, altered or worn sarees, and blouse pieces once cut"
    'CAREERS_ENABLED' => 'false', // true = the Careers page is shown
    'SHOP_GRIEVANCE_EMAIL' => '',
    'SHOP_GRIEVANCE_PHONE' => '',
    // The version of the Terms and Privacy Policy that a new sign-up accepts (stored with the time). Change it when either page changes.
    'POLICY_VERSION' => '1.1',
    // Orders above this many rupees ship free: the top bar of every page says so. Empty = the line is not shown. Whole rupees, for example 1999.
    // Full https addresses of the shop's pages. Only the ones set get an icon in the footer.
    'SHOP_SOCIAL_FACEBOOK' => '',
    'SHOP_SOCIAL_YOUTUBE' => '',
    'SHOP_SOCIAL_INSTAGRAM' => '',
    'SHOP_SOCIAL_WHATSAPP' => '',
    // REVIEWS_ENABLED: 'false' (default). 'true' = customers review delivered sarees; only reviews approved in the database (shop_reviews.status) show on the product page. Needs sql/014_reviews.sql.
    'REVIEWS_ENABLED' => 'false',
    // COD_ENABLED: 'false' (default). 'true' = cash on delivery may show at checkout, only while the ERP's COD settings are on too (Online Store > COD settings), SMS is on (a code to the delivery mobile for every COD order) and the order passes the max value, pincode and not-a-gift checks. Needs sql/025_cod.sql.
    'COD_ENABLED' => 'false',
    // COD_REFUND_TEXT_ON: 'false' (default). 'true' = returned COD orders say "refund to your UPI within 7 days" (staff collect the UPI ID by phone). Owner approval first.
    'COD_REFUND_TEXT_ON' => 'false',
    // COUPONS_ENABLED: 'false' (default). Keep false until the CA confirms the GST split and the ERP order API takes a discount. Needs sql/015_coupons.sql.
    'COUPONS_ENABLED' => 'false',
    'DELIVERY_PINCODES' => '', // SF25: comma-separated 6-digit pincodes we deliver to; empty = the product page pincode box says "Delivery details coming soon"
    'SHOP_SOCIAL_LINKEDIN' => '', // SF24: empty = the landing buttons/cards link to https://www.linkedin.com/ until the real profile is set
    'SHOP_SOCIAL_X' => '',        // SF24: same, https://x.com/
    // SF22: SOCIAL_INSTAGRAM / SOCIAL_FACEBOOK / SOCIAL_YOUTUBE / SOCIAL_WHATSAPP are accepted as other names for the four above (https only; empty = that icon and card hidden).
    // AI_TRYON_ENABLED: 'false' (default) = the try-on sections are hidden; 'true' = "Coming soon" + "Notify me" (account offers consent).
    'AI_TRYON_ENABLED' => 'false',
    // p26 AI try-on (all optional; used only when AI_TRYON_ENABLED is 'true'). No key = the try-on says "not available right now".
    // 'OPENAI_API_KEY' => '',            // your OpenAI key (keep it in config.local.php only)
    // 'OPENAI_IMAGE_MODEL' => 'gpt-image-1',
    // 'AI_TRYON_FREE_TRIES' => '6',      // successful tries per customer
    // 'AI_TRYON_DAILY_LIMIT' => '50',    // successful tries per day, whole site
    // 'AI_TRYON_QUALITY' => 'medium',    // low | medium | high
    // Google sign-in: the public OAuth client id (123-abc.apps.googleusercontent.com). Empty = no Google button. Not a secret.
    'GOOGLE_CLIENT_ID' => '',
    // 0 to 3600
    'CATALOG_CACHE_SECONDS' => '60',
    // Must be writable by PHP and NOT inside the web root. Empty = cache/catalog in the project folder.
    'CATALOG_CACHE_DIR' => '',
];
