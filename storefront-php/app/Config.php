<?php
declare(strict_types=1);

namespace Pratyangi;

/**
 * Settings, read once and checked at start-up. The messages name settings, never values.
 *
 * Where the values come from: a PHP file that returns an array of NAME => value. Its path is the environment variable PF_CONFIG,
 * otherwise config.local.php one level above the web root (the project folder). Tests build a Config straight from an array.
 * An empty string counts as unset.
 */
final class Config
{
    public readonly string $appEnv;
    public readonly bool $isProduction;
    public readonly string $dbHost;
    public readonly int $dbPort;
    public readonly string $dbName;
    public readonly string $dbUser;
    private readonly string $dbPass;
    /** @var list<string> */
    public readonly array $webOrigins;
    public readonly string $webUrl;
    public readonly int $sessionDays;
    /** RETURN_WINDOW_DAYS: days after delivery in which a return can be requested (UI7b; default 7). */
    public readonly int $returnWindowDays;
    /** p12: Shiprocket pickup location name + its pincode (empty = "Ships across India"); login is private. */
    public readonly string $shiprocketPickup;
    public readonly string $shiprocketPickupPin;
    private readonly ?string $shiprocketEmail;
    private readonly ?string $shiprocketPassword;
    /** p12 B5: SHIPPING_FLAT and FREE_SHIPPING_MIN in paise. */
    public readonly int $shippingFlatPaise;
    public readonly int $freeShippingMinPaise;
    public readonly int $trustProxy;
    public readonly string $logLevel;
    public readonly string $logDir;

    public readonly string $mailMode;
    public readonly ?string $smtpHost;
    public readonly int $smtpPort;
    public readonly ?string $smtpUser;
    private readonly ?string $smtpPass;
    public readonly string $smtpSecure;
    public readonly string $mailFrom;
    public readonly string $shopName;
    // the shop's company details (SHOP_*): every page footer, the policy pages and the emails read them from here; an empty one is simply not shown
    public readonly string $shopLegalName;
    public readonly string $shopAddress;
    public readonly string $shopGstin;
    public readonly string $shopPhone;
    public readonly string $shopSupportEmail;
    public readonly string $shopHours;
    /** SHOP_SINCE_YEAR: the founding year shown as "since <year>" (empty = no claim shown; only once the owner confirms it). */
    public readonly string $shopSinceYear;
    /** SF5 slots: emi (SHOP_EMI_BADGE), appStore/playStore (SHOP_APP_STORE_URL/SHOP_PLAY_STORE_URL), shipEta (SHIP_ETA_TEXT), returnDays (RETURN_DAYS), shippingReturns (SHIPPING_RETURNS_TEXT). */
    public readonly array $slots;
    /** @var list<string> the rotating messages of the top bar (SHOP_ANNOUNCEMENTS, pipe-separated) */
    public readonly array $shopAnnouncements;
    /** Company identity number (SHOP_CIN), WhatsApp number as digits with the country code (SHOP_WHATSAPP), and the Grievance Officer (SHOP_GRIEVANCE_*); empty = not shown. */
    public readonly string $shopCin;
    /** Shops & Establishments registration number (SHOP_SE_REG), shown on /contact only; empty = hidden. */
    public readonly string $shopSeReg;
    public readonly string $shopWhatsapp;
    public readonly string $shopGrievanceName;
    /** POL1: the policy pages' business decisions (plain text; '' = not decided, the page stays DRAFT). Keys: see POLICY_KEYS. */
    public readonly array $policy;
    /** CAREERS_ENABLED: the /careers page exists. */
    public readonly bool $careersEnabled;
    public const POLICY_KEYS = ['SHOP_GRIEVANCE_DESIGNATION' => '', 'DISPATCH_DAYS' => '', 'DELIVERY_DAYS' => '', 'SHIPPING_CHARGE_TEXT' => '', 'REFUND_DAYS' => '5-7',
        'CHANGE_OF_MIND_RETURNS' => '', 'EXCHANGE_ENABLED' => '', 'RETURN_PICKUP' => 'shiprocket', 'RETURN_SHIPPING_PAYER_TEXT' => '', 'DAMAGE_REPORT_HOURS' => '48', 'NON_RETURNABLE_TEXT' => ''];
    public readonly string $shopGrievanceEmail;
    /** FIX1: the Terms / Privacy version a sign-up accepts (stored in shop_terms_acceptance) */
    public readonly string $policyVersion;
    public readonly string $shopGrievancePhone;
    /** STAGING=true: every answer carries X-Robots-Tag: noindex. SERVER_CHECK_KEY: the secret of /server-check (empty = that page refuses). */
    public readonly bool $staging;
    /** @var list<string> settings that were ignored (App logs each as a warning) */
    public array $warnings = [];
    private readonly string $serverCheckKey;
    private readonly string $notifyAdminKey; // v54g: NOTIFY_ADMIN_KEY opens GET /admin/notify-requests (the ERP reads Notify me sign-ups)
    /** MAINTENANCE=true: every page answers 503 "We'll be right back", except for the addresses in MAINTENANCE_ALLOW_IP (comma-separated). */
    public readonly bool $maintenance;
    /** @var list<string> */
    public readonly array $maintenanceAllowIp;
    /** SF25: DELIVERY_PINCODES, comma-separated 6-digit pincodes we deliver to; [] = the pincode box says "Delivery details coming soon". @var list<string> */
    public readonly array $deliveryPincodes;
    /** @var array<string,string> facebook, youtube, instagram, whatsapp => https address */
    public readonly array $shopSocial;
    /** The public Google OAuth client id (GOOGLE_CLIENT_ID); null = no Google button and POST /auth/google answers 503. */
    public readonly ?string $googleClientId;
    /** Tests only (GOOGLE_SCRIPT_PATH): a same-site path that serves the sign-in script instead of Google's. Refused in production. */
    public readonly ?string $googleScriptPath;
    public readonly string $mailLogPath;

    public readonly string $erpMode;
    public readonly ?string $erpBaseUrl;
    private readonly ?string $erpApiKey;
    public readonly ?string $erpWarehouse;
    /** EP3q: which shop sends ERP orders: LIVE (default) or STAGING (test orders: TEST badge, never dispatched). Key ORDER_SOURCE. */
    public readonly string $orderSource;
    public readonly string $erpPriceRule;
    public readonly string $erpTaxMode;
    public readonly int $erpTimeoutMs;
    public readonly ?string $erpCaBundle;
    public readonly string $erpMockFile;
    public readonly int $catalogCacheSeconds;
    public readonly string $catalogCacheDir;
    /** UI8-F PHOTO_DIR: the customers' profile photos, outside the web root (default storage/avatars). */
    public readonly string $photoDir;
    private readonly ?string $erpOrderApiKey;

    // online orders and Razorpay (stage B1). Both switches default to off.
    /** SMS_ENABLED: while false (until the SMS template is approved) everything runs on email only. */
    public readonly bool $smsEnabled;
    /** SMS-FIX-2: shipped / delivered SMS only for a status change on or after this day (IST midnight, unix); null = key missing = no status SMS at all */
    public readonly ?int $smsStatusSince;
    public readonly string $orderOtp;
    public readonly bool $checkoutEnabled;
    /** DEMO_UI=true shows the mock preview screens (app/Demo/DemoData.php: checkout steps 2-3, payment methods, membership, reviews). On live (production without STAGING) ignored with a warning. */
    public readonly bool $demoUi;
    /** AI_TRYON_ENABLED: false (default) = the try-on sections are hidden (p17); true = "Coming soon" + "Notify me". */
    public readonly bool $aiTryOnEnabled;
    /** p26 AI try-on (all optional): OPENAI_API_KEY (none = "not available right now"), OPENAI_IMAGE_MODEL, AI_TRYON_FREE_TRIES per customer, AI_TRYON_DAILY_LIMIT for the whole site, AI_TRYON_QUALITY low|medium|high. */
    public readonly ?string $openaiKey;
    public readonly string $openaiModel;
    public readonly int $tryonFreeTries;
    public readonly int $tryonDailyLimit;
    public readonly string $tryonQuality;
    /** SF32 REVIEWS_ENABLED: false (default) = no review routes, the account Reviews page stays the empty card, the product page shows no stars. */
    public readonly bool $reviewsEnabled;
    /** SF34 COUPONS_ENABLED: false (default) = no coupon route, a coupon in a payment request is ignored, the Offers box says Coming soon. */
    public readonly bool $couponsEnabled;
    /** COD-1 COD_ENABLED: false (default) = no COD option, no COD route, whatever the ERP says. Both this and the ERP's COD settings must be on. */
    public readonly bool $codEnabled;
    /** COD-1 COD_REFUND_TEXT_ON: false (default) = the "refund to your UPI within 7 days" text for returned COD orders is not shown (owner approves first). */
    public readonly bool $codRefundTextOn;
    public readonly bool $paymentsEnabled;
    public readonly ?string $razorpayKeyId;
    private readonly ?string $razorpayKeySecret;
    private readonly ?string $razorpayWebhookSecret; // SF4: X-Razorpay-Signature key; empty = the webhook refuses every call
    public readonly string $razorpayBaseUrl;
    public readonly int $razorpayTimeoutMs;

    // mobile OTP sign-in (PHP-only addition)
    public readonly string $smsMode;
    public readonly ?string $smsApiUrl;
    public readonly ?string $smsUsername;
    private readonly ?string $smsApiKey;
    public readonly ?string $smsSenderId;
    public readonly ?string $smsOtpTemplateId;
    public readonly string $smsOtpTemplateText;
    public readonly ?string $smsHintTemplateId;
    public readonly string $smsHintTemplateText;
    public readonly string $smsLogPath;
    private readonly ?string $otpPepper;

    /** @param array<string,mixed> $values NAME => value */
    public function __construct(array $values)
    {
        $v = self::clean($values);
        // the names used in the stage C brief are accepted too; the original name wins when both are set
        foreach (['SMS_API_KEY' => 'SMS_APIKEY', 'SMS_TEMPLATE_ID' => 'SMS_OTP_TEMPLATE_ID', 'MAIL_HOST' => 'SMTP_HOST', 'MAIL_PORT' => 'SMTP_PORT', 'MAIL_USER' => 'SMTP_USER', 'MAIL_PASS' => 'SMTP_PASS', 'SOCIAL_INSTAGRAM' => 'SHOP_SOCIAL_INSTAGRAM', 'SOCIAL_FACEBOOK' => 'SHOP_SOCIAL_FACEBOOK', 'SOCIAL_YOUTUBE' => 'SHOP_SOCIAL_YOUTUBE', 'SOCIAL_WHATSAPP' => 'SHOP_SOCIAL_WHATSAPP', 'SOCIAL_LINKEDIN' => 'SHOP_SOCIAL_LINKEDIN', 'SOCIAL_X' => 'SHOP_SOCIAL_X'] as $alias => $name) {
            if (isset($v[$alias]) && !isset($v[$name])) {
                $v[$name] = $v[$alias];
            }
        }
        $problems = [];
        $root = dirname(__DIR__);

        $env = $v['APP_ENV'] ?? 'production';
        if (!in_array($env, ['production', 'development', 'test'], true)) {
            $problems[] = 'APP_ENV: must be production, development or test';
            $env = 'production';
        }
        $this->appEnv = $env;
        $this->isProduction = $env === 'production';

        $this->dbHost = (string) ($v['DB_HOST'] ?? '127.0.0.1');
        $this->dbPort = self::int($v, 'DB_PORT', 3306, 1, 65535, $problems);
        $this->dbName = self::required($v, 'DB_NAME', $problems);
        $this->dbUser = self::required($v, 'DB_USER', $problems);
        $this->dbPass = (string) ($v['DB_PASS'] ?? '');

        // production has no default: CORS, the CSRF origin check and the emailed links all depend on it
        if ($this->isProduction && !isset($v['WEB_ORIGIN'])) {
            $problems[] = 'WEB_ORIGIN: required in production (the website address, for example https://shop.example.com)';
        }
        $origins = [];
        $originProblem = $this->isProduction && !isset($v['WEB_ORIGIN']);
        foreach (explode(',', (string) ($v['WEB_ORIGIN'] ?? 'http://localhost:3000')) as $origin) {
            $origin = rtrim(trim($origin), '/');
            if ($origin === '') {
                continue;
            }
            $parts = parse_url($origin);
            $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
            if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === ''
                || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
                $problems[] = 'WEB_ORIGIN: every address must be just http(s)://host[:port], with no path, query or login';
                $originProblem = true;
                continue;
            }
            $origins[] = $origin;
        }
        if ($origins === [] && !$originProblem) {
            $problems[] = 'WEB_ORIGIN: needs at least one address';
        }
        $this->webOrigins = $origins;
        $this->webUrl = $origins[0] ?? 'http://localhost:3000';
        $this->sessionDays = self::int($v, 'SESSION_DAYS', 30, 1, 3650, $problems);
        $this->returnWindowDays = self::int($v, 'RETURN_WINDOW_DAYS', 7, 0, 60, $problems);
        // p12: Shiprocket (courier). On = email + password both set; the password is private and never logged.
        $this->shiprocketEmail = trim((string) ($v['SHIPROCKET_EMAIL'] ?? '')) === '' ? null : trim((string) $v['SHIPROCKET_EMAIL']);
        $this->shiprocketPassword = (string) ($v['SHIPROCKET_PASSWORD'] ?? '') === '' ? null : (string) $v['SHIPROCKET_PASSWORD'];
        $this->shiprocketPickup = trim((string) ($v['SHIPROCKET_PICKUP'] ?? 'warehouse')) ?: 'warehouse';
        $this->shiprocketPickupPin = trim((string) ($v['SHIPROCKET_PICKUP_PIN'] ?? ''));
        if ($this->shiprocketPickupPin !== '' && preg_match('/^[1-9]\d{5}$/D', $this->shiprocketPickupPin) !== 1) {
            $problems[] = 'SHIPROCKET_PICKUP_PIN: 6 digits, or empty';
            $this->shiprocketPickupPin = '';
        }
        // p12 B5: flat delivery charge below the free-delivery minimum (both whole rupees; 0 = always free)
        $this->shippingFlatPaise = self::int($v, 'SHIPPING_FLAT', 184, 0, 100000, $problems) * 100;
        $this->freeShippingMinPaise = self::int($v, 'FREE_SHIPPING_MIN', 2000, 0, 99999999, $problems) * 100;
        $this->trustProxy = self::int($v, 'TRUST_PROXY', 0, 0, 20, $problems);
        $level = (string) ($v['LOG_LEVEL'] ?? ($env === 'test' ? 'silent' : 'info'));
        if (!in_array($level, ['error', 'warn', 'info', 'debug', 'silent'], true)) {
            $problems[] = 'LOG_LEVEL: must be error, warn, info, debug or silent';
            $level = 'info';
        }
        $this->logLevel = $level;
        // FIX2: '' (as in the templates) also means storage/logs; before, '' sent every log line to the web server's own log
        $this->logDir = (string) ($v['LOG_DIR'] ?? '') ?: $root . '/storage/logs';
        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0775, true);
        }

        // mail
        $mailMode = (string) ($v['MAIL_MODE'] ?? ($this->isProduction ? 'smtp' : 'log'));
        if (!in_array($mailMode, ['smtp', 'log'], true)) {
            $problems[] = 'MAIL_MODE: must be smtp or log';
            $mailMode = 'smtp';
        }
        if ($mailMode === 'log' && $this->isProduction) {
            $problems[] = 'MAIL_MODE: "log" writes verification links and reset codes to a file, so it needs APP_ENV=development or APP_ENV=test';
        }
        $this->mailMode = $mailMode;
        $this->smtpHost = isset($v['SMTP_HOST']) ? (string) $v['SMTP_HOST'] : null;
        $secure = (string) ($v['SMTP_SECURE'] ?? '');
        if ($secure !== '' && !in_array($secure, ['tls', 'ssl', 'none'], true)) {
            $problems[] = 'SMTP_SECURE: must be tls (STARTTLS), ssl or none';
            $secure = '';
        }
        $this->smtpPort = self::int($v, 'SMTP_PORT', $secure === 'tls' ? 587 : 465, 1, 65535, $problems);
        $this->smtpSecure = $secure !== '' ? $secure : ($this->smtpPort === 465 ? 'ssl' : 'tls');
        // MAIL1: ssl on 587 (or tls on 465) hangs the TLS handshake instead of failing
        if (($this->smtpSecure === 'ssl' && $this->smtpPort === 587) || ($this->smtpSecure === 'tls' && $this->smtpPort === 465)) {
            $this->warnings[] = 'SMTP_SECURE/SMTP_PORT mismatch: use ssl with 465 or tls with 587 (now ' . $this->smtpSecure . ' with ' . $this->smtpPort . ')';
        }
        $this->smtpUser = isset($v['SMTP_USER']) ? (string) $v['SMTP_USER'] : null;
        $this->smtpPass = isset($v['SMTP_PASS']) ? (string) $v['SMTP_PASS'] : null;
        $this->mailFrom = (string) ($v['MAIL_FROM'] ?? 'Pratyangi Fashions <no-reply@pratyangifashions.com>');
        $shop = (string) ($v['SHOP_NAME'] ?? 'Pratyangi Fashions');
        if (mb_strlen($shop) > 80) {
            $problems[] = 'SHOP_NAME: at most 80 characters';
        }
        $this->shopName = $shop;
        // stored as plain text and escaped once, where it is printed: an entity typed into the settings (Sahiti&apos;s) is turned back into its character here
        $plain = static fn (string $s): string => html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->shopLegalName = $plain((string) ($v['SHOP_LEGAL_NAME'] ?? $shop));
        $this->shopAddress = $plain((string) ($v['SHOP_ADDRESS'] ?? ''));
        $this->shopGstin = strtoupper((string) ($v['SHOP_GSTIN'] ?? ''));
        $this->shopPhone = $plain((string) ($v['SHOP_PHONE'] ?? ''));
        $this->shopSupportEmail = (string) ($v['SHOP_SUPPORT_EMAIL'] ?? '');
        $this->shopHours = $plain((string) ($v['SHOP_HOURS'] ?? ''));
        $since = trim((string) ($v['SHOP_SINCE_YEAR'] ?? ''));
        if ($since !== '' && !preg_match('/^(1[89]|20)\d\d$/', $since)) {
            $this->warnings[] = 'SHOP_SINCE_YEAR ignored: must be a four-digit year';
            $since = '';
        }
        $this->shopSinceYear = $since;
        // SF5: data slots; '' / false = the slot is hidden (never sample text)
        $url = static fn (string $k): string => preg_match('#^https://[^\s<>"\']+$#D', (string) ($v[$k] ?? '')) === 1 ? (string) $v[$k] : '';
        $days = trim((string) ($v['RETURN_DAYS'] ?? ''));
        $this->slots = [
            'emi' => self::bool($v, 'SHOP_EMI_BADGE', $problems),
            'appStore' => $url('SHOP_APP_STORE_URL'),
            'playStore' => $url('SHOP_PLAY_STORE_URL'),
            'shipEta' => mb_substr(trim($plain((string) ($v['SHIP_ETA_TEXT'] ?? ''))), 0, 120),
            'returnDays' => preg_match('/^[1-9]\d?$/D', $days) === 1 ? (int) $days : 0,
            'shippingReturns' => mb_substr(trim($plain((string) ($v['SHIPPING_RETURNS_TEXT'] ?? ''))), 0, 1000),
        ];
        $this->shopAnnouncements = array_slice(array_values(array_filter(array_map(static fn (string $m): string => $plain(trim($m)), explode('|', (string) ($v['SHOP_ANNOUNCEMENTS'] ?? 'Authentic Handlooms|Handwoven by master artisans|Help on WhatsApp'))), static fn (string $m): bool => $m !== '')), 0, 6);
        foreach (['SHOP_LEGAL_NAME' => 120, 'SHOP_ADDRESS' => 300, 'SHOP_PHONE' => 40, 'SHOP_HOURS' => 120] as $name => $max) {
            if (mb_strlen((string) ($v[$name] ?? '')) > $max) {
                $problems[] = $name . ': at most ' . $max . ' characters';
            }
        }
        if ($this->shopGstin !== '' && preg_match('/^[0-9A-Z]{15}$/D', $this->shopGstin) !== 1) {
            $problems[] = 'SHOP_GSTIN: must be 15 letters and digits';
        }
        if ($this->shopSupportEmail !== '' && filter_var($this->shopSupportEmail, FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = 'SHOP_SUPPORT_EMAIL: must be an email address';
        }
        $this->shopCin = strtoupper((string) ($v['SHOP_CIN'] ?? ''));
        $this->shopSeReg = $plain((string) ($v['SHOP_SE_REG'] ?? ''));
        if (strlen($this->shopSeReg) > 60) {
            $problems[] = 'SHOP_SE_REG: at most 60 characters';
        }
        $this->shopWhatsapp = (string) ($v['SHOP_WHATSAPP'] ?? '');
        $this->shopGrievanceName = $plain((string) ($v['SHOP_GRIEVANCE_NAME'] ?? ''));
        $policy = [];
        foreach (self::POLICY_KEYS as $key => $default) {
            $policy[$key] = mb_substr(trim($plain((string) ($v[$key] ?? $default))), 0, 300);
        }
        foreach (['CHANGE_OF_MIND_RETURNS', 'EXCHANGE_ENABLED'] as $key) {
            if (!in_array($policy[$key], ['', 'yes', 'no'], true)) {
                $problems[] = $key . ': must be yes, no or empty';
                $policy[$key] = '';
            }
        }
        $this->policy = $policy;
        $this->careersEnabled = self::bool($v, 'CAREERS_ENABLED', $problems);
        $this->shopGrievanceEmail = (string) ($v['SHOP_GRIEVANCE_EMAIL'] ?? '');
        $this->policyVersion = (string) ($v['POLICY_VERSION'] ?? '1.1');
        if (preg_match('/^[0-9A-Za-z._-]{1,20}$/D', $this->policyVersion) !== 1) {
            $problems[] = 'POLICY_VERSION: 1 to 20 letters, digits, dots or dashes, for example 2026-11-04';
        }
        $this->shopGrievancePhone = $plain((string) ($v['SHOP_GRIEVANCE_PHONE'] ?? ''));
        if ($this->shopCin !== '' && preg_match('/^[LU]\d{5}[A-Z]{2}\d{4}[A-Z]{3}\d{6}$/D', $this->shopCin) !== 1) {
            $problems[] = 'SHOP_CIN: must be 21 characters, for example U12345TG2020PTC123456';
        }
        if ($this->shopWhatsapp !== '' && preg_match('/^[1-9]\d{7,14}$/D', $this->shopWhatsapp) !== 1) {
            $problems[] = 'SHOP_WHATSAPP: digits only with the country code, for example 919876543210';
        }
        if ($this->shopGrievanceEmail !== '' && filter_var($this->shopGrievanceEmail, FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = 'SHOP_GRIEVANCE_EMAIL: must be an email address';
        }
        foreach (['SHOP_GRIEVANCE_NAME' => 80, 'SHOP_GRIEVANCE_PHONE' => 40] as $name => $max) {
            if (mb_strlen((string) ($v[$name] ?? '')) > $max) {
                $problems[] = $name . ': at most ' . $max . ' characters';
            }
        }
        $this->staging = self::bool($v, 'STAGING', $problems);
        $this->maintenance = self::bool($v, 'MAINTENANCE', $problems);
        $this->maintenanceAllowIp = array_values(array_filter(array_map('trim', explode(',', (string) ($v['MAINTENANCE_ALLOW_IP'] ?? '')))));
        foreach ($this->maintenanceAllowIp as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $problems[] = 'MAINTENANCE_ALLOW_IP: a comma-separated list of IP addresses';
                break;
            }
        }
        $this->serverCheckKey = (string) ($v['SERVER_CHECK_KEY'] ?? '');
        if ($this->serverCheckKey !== '' && strlen($this->serverCheckKey) < 16) {
            $problems[] = 'SERVER_CHECK_KEY: at least 16 characters, or empty';
        }
        $this->notifyAdminKey = (string) ($v['NOTIFY_ADMIN_KEY'] ?? '');
        if ($this->notifyAdminKey !== '' && strlen($this->notifyAdminKey) < 32) {
            $problems[] = 'NOTIFY_ADMIN_KEY: at least 32 characters, or empty';
        }
        $pins = array_values(array_filter(array_map('trim', explode(',', (string) ($v['DELIVERY_PINCODES'] ?? ''))), static fn (string $p): bool => $p !== ''));
        foreach ($pins as $p) {
            if (preg_match('/^[1-9][0-9]{5}$/D', $p) !== 1) {
                $problems[] = 'DELIVERY_PINCODES: every entry must be a 6-digit pincode';
                $pins = [];
                break;
            }
        }
        $this->deliveryPincodes = $pins;
        $social = [];
        foreach (['facebook', 'youtube', 'instagram', 'whatsapp', 'linkedin', 'x'] as $network) {
            $url = (string) ($v['SHOP_SOCIAL_' . strtoupper($network)] ?? '');
            if ($url === '') {
                continue;
            }
            if (preg_match('#^https://[^\s<>"' . "'" . ']+$#D', $url) !== 1) {
                $problems[] = 'SHOP_SOCIAL_' . strtoupper($network) . ': must be an https address';
                continue;
            }
            $social[$network] = $url;
        }
        $this->shopSocial = $social;
        $google = trim((string) ($v['GOOGLE_CLIENT_ID'] ?? ''));
        if ($google !== '' && preg_match('/^[A-Za-z0-9._-]{10,200}$/D', $google) !== 1) {
            $problems[] = 'GOOGLE_CLIENT_ID: must look like 123-abc.apps.googleusercontent.com, or be empty';
            $google = '';
        }
        $this->googleClientId = $google === '' ? null : $google;
        $gsi = trim((string) ($v['GOOGLE_SCRIPT_PATH'] ?? ''));
        if ($gsi !== '' && (preg_match('#^/[A-Za-z0-9._-]{1,80}$#D', $gsi) !== 1 || $this->isProduction)) {
            $problems[] = 'GOOGLE_SCRIPT_PATH: only for tests (a path like /__gsi.js) and never in production';
            $gsi = '';
        }
        $this->googleScriptPath = $gsi === '' ? null : $gsi;
        $this->mailLogPath = (string) ($v['MAIL_LOG_PATH'] ?? $this->logDir . '/mail.log');

        // ERP
        $erpMode = (string) ($v['ERP_MODE'] ?? 'off');
        if (!in_array($erpMode, ['off', 'mock', 'http'], true)) {
            $problems[] = 'ERP_MODE: must be off, mock or http';
            $erpMode = 'off';
        }
        if ($erpMode === 'mock' && $this->isProduction) {
            $problems[] = 'ERP_MODE: "mock" serves invented products, so it needs APP_ENV=development or APP_ENV=test';
        }
        $this->erpMode = $erpMode;
        $baseUrl = isset($v['ERP_BASE_URL']) ? (string) $v['ERP_BASE_URL'] : null;
        // ERP_CATALOG_KEY opens api/catalog_*.php; ERP_API_KEY is the older name of the same key
        $apiKey = isset($v['ERP_CATALOG_KEY']) ? (string) $v['ERP_CATALOG_KEY'] : (isset($v['ERP_API_KEY']) ? (string) $v['ERP_API_KEY'] : null);
        if ($erpMode === 'http') {
            if ($baseUrl === null) {
                $problems[] = 'ERP_BASE_URL: required when ERP_MODE=http';
            } else {
                $parts = parse_url($baseUrl);
                $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
                if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
                    $problems[] = 'ERP_BASE_URL: must be a full http(s) web address';
                } elseif ($this->isProduction && $scheme !== 'https') {
                    $problems[] = 'ERP_BASE_URL: must be an https address in production, because the ERP key travels with every request';
                } elseif (isset($parts['user']) || isset($parts['pass'])) {
                    $problems[] = 'ERP_BASE_URL: must not contain a user name or password';
                }
            }
            if ($apiKey === null) {
                $problems[] = 'ERP_CATALOG_KEY: required when ERP_MODE=http';
            } elseif (strlen($apiKey) < 32) {
                $problems[] = 'ERP_CATALOG_KEY: must be at least 32 characters';
            }
        }
        $this->erpBaseUrl = $baseUrl;
        $this->erpApiKey = $apiKey;
        $warehouse = isset($v['ERP_WAREHOUSE']) ? trim((string) $v['ERP_WAREHOUSE']) : null;
        if ($warehouse !== null && ($warehouse === '' || mb_strlen($warehouse) > 120)) {
            $problems[] = 'ERP_WAREHOUSE: 1 to 120 characters';
            $warehouse = null;
        }
        $this->erpWarehouse = $warehouse;
        $source = strtoupper(trim((string) ($v['ORDER_SOURCE'] ?? 'LIVE')));
        if (!in_array($source, ['LIVE', 'STAGING'], true)) {
            $problems[] = 'ORDER_SOURCE: LIVE or STAGING';
            $source = 'LIVE';
        }
        $this->orderSource = $source;
        $rule = (string) ($v['ERP_PRICE_RULE'] ?? 'offer-else-retail');
        if (!in_array($rule, ['offer-else-retail', 'retail-only'], true)) {
            $problems[] = 'ERP_PRICE_RULE: must be offer-else-retail or retail-only';
            $rule = 'offer-else-retail';
        }
        $this->erpPriceRule = $rule;
        // FIX3 (decision 4 Nov): ERP prices INCLUDE GST. "exclusive" (tax on top) is refused so an old settings file cannot overcharge
        $tax = (string) ($v['ERP_TAX_MODE'] ?? 'inclusive');
        if (!in_array($tax, ['inclusive', 'none'], true)) {
            $problems[] = $tax === 'exclusive' ? 'ERP_TAX_MODE: "exclusive" is no longer used; ERP prices include GST: set inclusive' : 'ERP_TAX_MODE: must be inclusive or none';
            $tax = 'inclusive';
        }
        $this->erpTaxMode = $tax;
        $this->erpTimeoutMs = self::int($v, 'ERP_TIMEOUT_MS', 8000, 500, 9000, $problems);
        $bundle = isset($v['ERP_CA_BUNDLE']) ? (string) $v['ERP_CA_BUNDLE'] : null;
        if ($bundle !== null && !is_file($bundle)) {
            $problems[] = 'ERP_CA_BUNDLE: the file does not exist';
            $bundle = null;
        }
        $this->erpCaBundle = $bundle;
        $this->erpMockFile = (string) ($v['ERP_MOCK_FILE'] ?? $root . '/tests/fixtures/mock_erp.json');
        $this->catalogCacheSeconds = self::int($v, 'CATALOG_CACHE_SECONDS', 60, 0, 60, $problems); // p10: stock seen online at most 60 s old
        $this->catalogCacheDir = (string) ($v['CATALOG_CACHE_DIR'] ?? $root . '/cache/catalog');
        $this->photoDir = (string) ($v['PHOTO_DIR'] ?? '') ?: $root . '/storage/avatars';

        // ERP_ORDER_KEY opens api/order_create.php only. It never falls back to the catalogue key: each key opens its own endpoints.
        $orderKey = isset($v['ERP_ORDER_KEY']) ? (string) $v['ERP_ORDER_KEY'] : (isset($v['ERP_ORDER_API_KEY']) ? (string) $v['ERP_ORDER_API_KEY'] : null);
        $orderKey = $orderKey === null || trim($orderKey) === '' ? null : trim($orderKey); // ERP1: empty = no orders are ever sent (staging: catalogue key only)
        if ($orderKey !== null && strlen($orderKey) < 32) {
            $problems[] = 'ERP_ORDER_KEY: must be at least 32 characters';
            $orderKey = null;
        }
        $this->erpOrderApiKey = $orderKey;

        // Razorpay: test keys only outside production. A live key needs APP_ENV=production AND RAZORPAY_ALLOW_LIVE=true.
        $this->smsEnabled = self::bool($v, 'SMS_ENABLED', $problems);
        $since = trim((string) ($v['SMS_STATUS_SINCE'] ?? ''));
        $sinceAt = $since === '' ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $since, new \DateTimeZone('Asia/Kolkata'));
        if ($since !== '' && ($sinceAt === false || $sinceAt->format('Y-m-d') !== $since)) {
            $problems[] = 'SMS_STATUS_SINCE: must be a date like 2026-11-25';
        }
        $this->smsStatusSince = $sinceAt instanceof \DateTimeImmutable ? $sinceAt->getTimestamp() : null;
        // when an order needs a code sent to its delivery number (only while SMS_ENABLED=true): cod = every cash-on-delivery order, always = every order, new_number = a number not verified yet, off = never
        $orderOtp = strtolower(trim((string) ($v['ORDER_OTP'] ?? 'cod')));
        if (!in_array($orderOtp, ['cod', 'always', 'new_number', 'off'], true)) {
            $problems[] = 'ORDER_OTP: must be cod, always, new_number or off';
            $orderOtp = 'cod';
        }
        $this->orderOtp = $orderOtp;
        $this->checkoutEnabled = self::bool($v, 'CHECKOUT_ENABLED', $problems);
        $this->paymentsEnabled = self::bool($v, 'PAYMENTS_ENABLED', $problems);
        // FIX2: a flag must never stop the site; on live (production without STAGING) DEMO_UI is ignored with a warning
        $this->aiTryOnEnabled = self::bool($v, 'AI_TRYON_ENABLED', $problems);
        $this->openaiKey = isset($v['OPENAI_API_KEY']) && trim((string) $v['OPENAI_API_KEY']) !== '' ? trim((string) $v['OPENAI_API_KEY']) : null;
        $this->openaiModel = isset($v['OPENAI_IMAGE_MODEL']) && preg_match('/^[A-Za-z0-9._-]{1,40}$/D', (string) $v['OPENAI_IMAGE_MODEL']) === 1 ? (string) $v['OPENAI_IMAGE_MODEL'] : 'gpt-image-1';
        $this->tryonFreeTries = self::int($v, 'AI_TRYON_FREE_TRIES', 6, 0, 1000, $problems);
        $this->tryonDailyLimit = self::int($v, 'AI_TRYON_DAILY_LIMIT', 50, 0, 100000, $problems);
        $this->tryonQuality = in_array((string) ($v['AI_TRYON_QUALITY'] ?? ''), ['low', 'medium', 'high'], true) ? (string) $v['AI_TRYON_QUALITY'] : 'medium';
        $this->reviewsEnabled = self::bool($v, 'REVIEWS_ENABLED', $problems);
        $this->couponsEnabled = self::bool($v, 'COUPONS_ENABLED', $problems);
        $this->codEnabled = self::bool($v, 'COD_ENABLED', $problems);
        $this->codRefundTextOn = self::bool($v, 'COD_REFUND_TEXT_ON', $problems);
        $demoUi = self::bool($v, 'DEMO_UI', $problems);
        if ($demoUi && $this->isProduction && !$this->staging) {
            $this->warnings[] = 'DEMO_UI=true ignored: the preview screens show made-up data, allowed only with STAGING=true';
            $demoUi = false;
        }
        $this->demoUi = $demoUi;
        // ERP1: without an order key the ERP never receives an order; that is a valid set-up (staging), not a start-up error
        // SF5: staging + Razorpay TEST keys may take test payments without an order key; the paid order then stays "confirming" (nothing reaches the live ERP)
        $stagingTestPay = $this->staging && str_starts_with(isset($v['RAZORPAY_KEY_ID']) ? (string) $v['RAZORPAY_KEY_ID'] : '', 'rzp_test_');
        $this->ordersOpen = $this->paymentsEnabled && $this->checkoutEnabled && ($erpMode !== 'http' || $orderKey !== null || $stagingTestPay);
        $keyId = isset($v['RAZORPAY_KEY_ID']) ? (string) $v['RAZORPAY_KEY_ID'] : null;
        $keySecret = isset($v['RAZORPAY_KEY_SECRET']) ? (string) $v['RAZORPAY_KEY_SECRET'] : null;
        if ($keyId !== null && preg_match('/^rzp_(test|live)_[A-Za-z0-9]{6,40}$/D', $keyId) !== 1) {
            $problems[] = 'RAZORPAY_KEY_ID: must look like rzp_test_... or rzp_live_...';
            $keyId = null;
        }
        if ($keyId !== null && str_starts_with($keyId, 'rzp_live_') && !($this->isProduction && self::bool($v, 'RAZORPAY_ALLOW_LIVE', $problems))) {
            $problems[] = 'RAZORPAY_KEY_ID: a live key (rzp_live_) is refused unless APP_ENV=production and RAZORPAY_ALLOW_LIVE=true';
            $keyId = null;
        }
        if ($this->paymentsEnabled && ($keyId === null || $keySecret === null) && !self::hasProblem($problems, 'RAZORPAY_KEY_ID')) {
            $problems[] = 'RAZORPAY_KEY_ID / RAZORPAY_KEY_SECRET: both required when PAYMENTS_ENABLED=true';
        }
        $this->razorpayKeyId = $keyId;
        $this->razorpayKeySecret = $keySecret;
        $hook = trim((string) ($v['RAZORPAY_WEBHOOK_SECRET'] ?? ''));
        $this->razorpayWebhookSecret = $hook === '' ? null : $hook;
        $rzpBase = rtrim((string) ($v['RAZORPAY_API_BASE_URL'] ?? 'https://api.razorpay.com'), '/');
        $rzpHost = strtolower((string) parse_url($rzpBase, PHP_URL_HOST));
        $rzpLocal = !$this->isProduction && parse_url($rzpBase, PHP_URL_SCHEME) === 'http' && in_array($rzpHost, ['127.0.0.1', 'localhost'], true);
        if ($rzpBase !== 'https://api.razorpay.com' && !$rzpLocal) {
            $problems[] = 'RAZORPAY_API_BASE_URL: must be https://api.razorpay.com (a local http address is allowed outside production, for a fake)';
            $rzpBase = 'https://api.razorpay.com';
        }
        $this->razorpayBaseUrl = $rzpBase;
        $this->razorpayTimeoutMs = self::int($v, 'RAZORPAY_TIMEOUT_MS', 8000, 500, 9000, $problems);

        // mobile OTP: the pepper keys the stored code hashes; log mode writes live codes to a file, so it is development/test only
        $pepper = isset($v['OTP_PEPPER']) ? (string) $v['OTP_PEPPER'] : null;
        if ($pepper !== null && strlen($pepper) < 32) {
            $problems[] = 'OTP_PEPPER: must be at least 32 characters (a long random secret)';
            $pepper = null;
        }
        if ($pepper === null && $this->isProduction && !self::hasProblem($problems, 'OTP_PEPPER')) {
            $problems[] = 'OTP_PEPPER: required in production';
        }
        $this->otpPepper = $pepper;
        $smsMode = (string) ($v['SMS_MODE'] ?? ($this->isProduction && $this->smsEnabled ? 'http' : 'log'));
        if (!in_array($smsMode, ['log', 'http'], true)) {
            $problems[] = 'SMS_MODE: must be log or http';
            $smsMode = 'log';
        }
        if ($smsMode === 'log' && $this->isProduction && $this->smsEnabled) {
            $problems[] = 'SMS_MODE: "log" writes one-time codes to a file, so it needs APP_ENV=development or APP_ENV=test';
        }
        $this->smsMode = $smsMode;
        $smsUrl = isset($v['SMS_API_URL']) ? (string) $v['SMS_API_URL'] : null;
        $this->smsUsername = isset($v['SMS_USERNAME']) ? (string) $v['SMS_USERNAME'] : null;
        $this->smsApiKey = isset($v['SMS_APIKEY']) ? (string) $v['SMS_APIKEY'] : null;
        $this->smsSenderId = isset($v['SMS_SENDER_ID']) ? (string) $v['SMS_SENDER_ID'] : null;
        $this->smsOtpTemplateId = isset($v['SMS_OTP_TEMPLATE_ID']) ? (string) $v['SMS_OTP_TEMPLATE_ID'] : null;
        // SMS5: unused and no longer checked; the DLT template IDs and texts live in app/Sms/SmsTemplates.php
        $templateText = (string) ($v['SMS_OTP_TEMPLATE_TEXT'] ?? '');
        $this->smsOtpTemplateText = $templateText;
        $this->smsHintTemplateId = isset($v['SMS_HINT_TEMPLATE_ID']) ? (string) $v['SMS_HINT_TEMPLATE_ID'] : null;
        $hintText = (string) ($v['SMS_HINT_TEMPLATE_TEXT'] ?? 'Your Pratyangi Fashions account email is {#var#}');
        if (substr_count($hintText, '{#var#}') !== 1 || mb_strlen($hintText) > 300) {
            $problems[] = 'SMS_HINT_TEMPLATE_TEXT: must contain {#var#} exactly once (it is replaced by the masked email) and be at most 300 characters';
            $hintText = 'Your account email is {#var#}';
        }
        $this->smsHintTemplateText = $hintText;
        if ($smsMode === 'http' && $this->smsEnabled) {
            foreach (['SMS_API_URL', 'SMS_USERNAME', 'SMS_APIKEY', 'SMS_SENDER_ID'] as $name) { // SMS5: no SMS_OTP_TEMPLATE_ID (SmsTemplates.php)
                if (trim((string) ($v[$name] ?? '')) === '') { // SF20: empty counts as missing (the value is never printed)
                    $problems[] = $name . ': required when SMS_MODE=http';
                }
            }
            if ($smsUrl !== null) {
                $parts = parse_url($smsUrl);
                $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
                $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
                // https only. A plain http address is allowed for a gateway on this machine, outside production (the tests' fake gateway).
                $local = !$this->isProduction && $scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true);
                if (!is_array($parts) || $host === '' || ($scheme !== 'https' && !$local)) {
                    $problems[] = 'SMS_API_URL: must be an https web address';
                } elseif (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                    $problems[] = 'SMS_API_URL: must not contain a user name, password or fragment';
                }
            }
        }
        $this->smsApiUrl = $smsUrl;
        $this->smsLogPath = (string) ($v['SMS_LOG_PATH'] ?? $this->logDir . '/sms.log');

        if ($problems !== []) {
            throw new ConfigException("Invalid settings:\n  " . implode("\n  ", $problems));
        }
    }

    /** Loads the settings file named by PF_CONFIG, or config.local.php in the project folder. */
    public static function load(): self
    {
        $env = getenv('PF_CONFIG');
        $path = ($env !== false && $env !== '') ? $env : dirname(__DIR__) . '/config.local.php';
        if (!is_file($path)) {
            throw new ConfigException('Settings file not found. Copy config.example.php to config.local.php (above the web root) or set PF_CONFIG.');
        }
        $values = (static function (string $file): mixed {
            return require $file;
        })($path);
        if (!is_array($values)) {
            throw new ConfigException('The settings file must return an array of NAME => value.');
        }
        return new self($values);
    }

    public function dbPassword(): string
    {
        return $this->dbPass;
    }

    public function smtpPassword(): ?string
    {
        return $this->smtpPass;
    }

    public function erpApiKey(): ?string
    {
        return $this->erpApiKey;
    }

    /** ERP1: an order can be taken: payments and checkout on, and (with the real ERP) an order key to send it with. */
    public readonly bool $ordersOpen;

    /** The key for api/order_create.php (ERP_ORDER_KEY). Null = not set; there is no fallback to the catalogue key. */
    public function erpOrderApiKey(): ?string
    {
        return $this->erpOrderApiKey;
    }

    /** @return array{0:string,1:string}|null Shiprocket login (email, password); null = not set */
    public function shiprocketLogin(): ?array
    {
        return $this->shiprocketEmail === null || $this->shiprocketPassword === null ? null : [$this->shiprocketEmail, $this->shiprocketPassword];
    }

    /** p12 B5: the delivery charge for goods worth $goodsPaise after coupon. */
    public function shippingPaise(int $goodsPaise): int
    {
        return $goodsPaise < $this->freeShippingMinPaise ? $this->shippingFlatPaise : 0;
    }

    public function razorpayKeySecret(): ?string
    {
        return $this->razorpayKeySecret;
    }

    public function razorpayWebhookSecret(): ?string
    {
        return $this->razorpayWebhookSecret;
    }

    /** "test" or "live" from the key id prefix; null without a usable key. */
    public function razorpayMode(): ?string
    {
        return $this->razorpayKeyId === null ? null : (str_starts_with($this->razorpayKeyId, 'rzp_live_') ? 'live' : 'test');
    }

    public function smsApiKey(): ?string
    {
        return $this->smsApiKey;
    }

    /** The secret that keys the stored one-time code hashes; null = mobile sign-in is not set up. */
    public function otpPepper(): ?string
    {
        return $this->otpPepper;
    }

    /** @param list<string> $problems */
    private static function hasProblem(array $problems, string $name): bool
    {
        foreach ($problems as $problem) {
            if (str_starts_with($problem, $name . ':')) {
                return true;
            }
        }
        return false;
    }

    /** Keeps secrets out of var_dump and logs. */
    public function __debugInfo(): array
    {
        return ['appEnv' => $this->appEnv, 'erpMode' => $this->erpMode, 'mailMode' => $this->mailMode];
    }

    /**
     * Empty strings count as unset; scalars become strings (environment-style), so "30" and 30 are the same.
     * @param array<string,mixed> $values
     * @return array<string,string>
     */
    private static function clean(array $values): array
    {
        $out = [];
        foreach ($values as $name => $value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            if (!is_scalar($value)) {
                continue;
            }
            $value = (string) $value;
            if ($value !== '') {
                $out[(string) $name] = $value;
            }
        }
        return $out;
    }

    /** @param array<string,string> $v @param list<string> $problems */
    private static function int(array $v, string $name, int $default, int $min, int $max, array &$problems): int
    {
        if (!isset($v[$name])) {
            return $default;
        }
        if (preg_match('/^\d{1,9}$/D', $v[$name]) !== 1 || (int) $v[$name] < $min || (int) $v[$name] > $max) {
            $problems[] = $name . ': must be a whole number from ' . $min . ' to ' . $max;
            return $default;
        }
        return (int) $v[$name];
    }

    /** @param array<string,string> $v @param list<string> $problems */
    /** v54g: true when NOTIFY_ADMIN_KEY is set and $given is that key (constant time). */
    public function notifyAdminKeyMatches(string $given): bool
    {
        return $this->notifyAdminKey !== '' && hash_equals($this->notifyAdminKey, $given);
    }

    /** REV-1: HMAC-SHA256 of $data with NOTIFY_ADMIN_KEY (the admin page cookie); '' when the key is not set (nobody can sign in). */
    public function notifyAdminSign(string $data): string
    {
        return $this->notifyAdminKey === '' ? '' : hash_hmac('sha256', $data, $this->notifyAdminKey);
    }

    /** True when SERVER_CHECK_KEY is set and $given is that key (compared in constant time). */
    public function serverCheckKeyMatches(string $given): bool
    {
        return $this->serverCheckKey !== '' && hash_equals($this->serverCheckKey, $given);
    }

    private static function bool(array $v, string $name, array &$problems): bool
    {
        if (!isset($v[$name])) {
            return false;
        }
        if (!in_array($v[$name], ['true', 'false'], true)) {
            $problems[] = $name . ': must be true or false';
            return false;
        }
        return $v[$name] === 'true';
    }

    /** @param array<string,string> $v @param list<string> $problems */
    private static function required(array $v, string $name, array &$problems): string
    {
        if (!isset($v[$name])) {
            $problems[] = $name . ': required';
            return '';
        }
        return $v[$name];
    }
}
