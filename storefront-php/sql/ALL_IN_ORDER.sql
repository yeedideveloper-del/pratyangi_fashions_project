-- ALL_IN_ORDER.sql: every table of the shop in one file, for a FRESH empty MySQL 8 database (cPanel > phpMyAdmin > pick the database > Import).
-- LIVE1: generated from the numbered files in this folder, in this order: 001, 002, 003, 003b, 004 ... 012. Run it ONCE on an empty database; not for an older database.

-- ===== 001_phase1_accounts.sql =====
-- Phase 1: accounts. Same tables, columns, index and unique-key names as the Node API's first migration
-- (apps/api/prisma/migrations/20261017000000_init), minus the tables later phases add
-- (shop_customer_identities for Google, shop_customer_addresses, orders, payments).
-- MySQL 8, InnoDB, utf8mb4. All times are UTC (the PHP connection sets time_zone = '+00:00').
-- NOT YET RUN anywhere. Apply to a fresh database only, after review.

CREATE TABLE IF NOT EXISTS `shop_customers` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(80) NOT NULL,
    `email` VARCHAR(254) NOT NULL,
    `password_hash` VARCHAR(255) NULL,
    `email_verified_at` DATETIME(3) NULL,
    `picture_url` VARCHAR(500) NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    UNIQUE INDEX `uq_shop_customers_email`(`email`),
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shop_sessions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `expires_at` DATETIME(3) NOT NULL,
    `user_agent` VARCHAR(255) NULL,

    UNIQUE INDEX `uq_shop_sessions_token`(`token_hash`),
    INDEX `idx_shop_sessions_customer`(`customer_id`),
    INDEX `idx_shop_sessions_expiry`(`expires_at`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_sessions_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shop_password_resets` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `code_hash` CHAR(64) NOT NULL,
    `attempts` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `expires_at` DATETIME(3) NOT NULL,

    INDEX `idx_shop_resets_customer`(`customer_id`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_password_resets_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shop_email_verifications` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `expires_at` DATETIME(3) NOT NULL,

    UNIQUE INDEX `uq_shop_email_verification_token`(`token_hash`),
    INDEX `idx_shop_email_verification_customer`(`customer_id`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_email_verifications_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 002_rate_limits.sql =====
-- Phase 1: request counts for the rate limiter (PHP-only; the Node API keeps them in memory).
-- One row per (bucket + hashed client address, window). The app does
--   INSERT ... ON DUPLICATE KEY UPDATE hits = hits + 1
-- and deletes windows older than two hours now and then. window_start is unix seconds (aligned to the window length).
-- NOT YET RUN anywhere.

CREATE TABLE IF NOT EXISTS `shop_rate_limits` (
    `bucket_key` VARCHAR(100) NOT NULL,
    `window_start` INT UNSIGNED NOT NULL,
    `hits` INT UNSIGNED NOT NULL DEFAULT 0,

    PRIMARY KEY (`bucket_key`, `window_start`),
    INDEX `idx_shop_rate_limits_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin;

-- ===== 003_mobile_otp.sql =====
-- PHP-only addition (not in the Node API): sign in with a mobile number and a one-time code sent by SMS.
-- See docs/API_CONTRACT.md, section "PHP-only additions".
-- MySQL 8, InnoDB, utf8mb4. All times are UTC.
-- NOT RUN ANYWHERE except the throwaway pratyangi_php_test database on 127.0.0.1:3399. Apply ONCE, after review: the ALTER is not repeatable.
--
-- shop_customers.email becomes nullable: an account created with a mobile number has no email. This is safe for the existing code:
-- the UNIQUE index allows many NULLs, every email lookup is `email = ?` (never matches NULL), and the mail code skips a missing address.
-- The mobile is stored as +91XXXXXXXXXX. `contact_email` is a plain, UNVERIFIED contact field typed during mobile signup:
-- it is never looked up, never unique, never used to sign in, reset a password or merge accounts (those only ever use `email`).

ALTER TABLE `shop_customers`
    MODIFY `email` VARCHAR(254) NULL,
    ADD COLUMN `mobile` VARCHAR(16) NULL AFTER `email`,
    ADD COLUMN `contact_email` VARCHAR(254) NULL AFTER `mobile`,
    ADD UNIQUE INDEX `uq_shop_customers_mobile`(`mobile`);

CREATE TABLE IF NOT EXISTS `shop_otp_codes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `mobile` VARCHAR(16) NOT NULL,
    `code_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME(3) NOT NULL,
    `attempts` INT NOT NULL DEFAULT 0,
    `consumed_at` DATETIME(3) NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `ip_hash` CHAR(64) NULL,

    INDEX `idx_shop_otp_mobile`(`mobile`, `id`),
    INDEX `idx_shop_otp_expiry`(`expires_at`),
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 003b_verification_codes.sql =====
-- PHP-only addition (not in the Node API): one table for every 6-digit code the shop sends, by channel and purpose.
-- See docs/API_CONTRACT.md, section "PHP-only additions" (11.3).
-- MySQL 8, InnoDB, utf8mb4. All times are UTC.
-- NOT RUN ANYWHERE except the throwaway pratyangi_php_test database on 127.0.0.1:3399. Needs sql/003_mobile_otp.sql first. Safe to run twice.
--
-- shop_verification_codes: channel 'email' | 'mobile'; purpose 'login' | 'email_verify' | 'mobile_verify' | 'reset'; target = the address or
-- +91XXXXXXXXXX the code was sent to. A code only ever opens the (channel, purpose, target) it was made for: the stored hash covers all
-- three, and every lookup filters on all three. customer_id is set for the signed-in purposes and for reset (the account the code was sent for).
-- shop_otp_codes (003) is no longer written to; it stays so the older migration still applies.
--
-- shop_customers.mobile_verified_at: a mobile number is stored on an account only after a code sent to it was entered, so this is set whenever
-- `mobile` is. email_verified_at already exists (001).

CREATE TABLE IF NOT EXISTS `shop_verification_codes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `channel` VARCHAR(8) NOT NULL,
    `purpose` VARCHAR(16) NOT NULL,
    `target` VARCHAR(254) NOT NULL,
    `customer_id` INT NULL,
    `code_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME(3) NOT NULL,
    `attempts` INT NOT NULL DEFAULT 0,
    `consumed_at` DATETIME(3) NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `ip_hash` CHAR(64) NULL,

    INDEX `idx_shop_vcodes_target`(`channel`, `purpose`, `target`, `id`),
    INDEX `idx_shop_vcodes_expiry`(`expires_at`),
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

SET @pf_has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_customers' AND COLUMN_NAME = 'mobile_verified_at');
SET @pf_sql := IF(@pf_has_col = 0, 'ALTER TABLE `shop_customers` ADD COLUMN `mobile_verified_at` DATETIME(3) NULL AFTER `email_verified_at`', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- numbers stored by the 003 sign-in were proved with a code, so they count as verified
UPDATE `shop_customers` SET `mobile_verified_at` = `created_at` WHERE `mobile` IS NOT NULL AND `mobile_verified_at` IS NULL;

-- ===== 004_addresses.sql =====
-- Stage A: Address book
-- MySQL 8, InnoDB, utf8mb4. All times are UTC.

CREATE TABLE IF NOT EXISTS `shop_customer_addresses` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `type` VARCHAR(10) NOT NULL DEFAULT 'Home',
    `label` VARCHAR(30) NOT NULL DEFAULT '',
    `recipient_name` VARCHAR(80) NOT NULL,
    `phone` CHAR(10) NOT NULL,
    `alternate_phone` CHAR(10) NULL,
    `house` VARCHAR(120) NOT NULL,
    `street` VARCHAR(160) NOT NULL,
    `city` VARCHAR(60) NOT NULL,
    `state` VARCHAR(60) NOT NULL,
    `pincode` CHAR(6) NOT NULL,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    INDEX `idx_shop_addresses_customer`(`customer_id`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_customer_addresses_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 005_orders.sql =====
-- Stage B1: online orders (Razorpay). No cash-on-delivery path. MySQL 8, InnoDB, utf8mb4. All times are UTC, money is whole paise.
-- status: PAYMENT_PENDING -> PAID_PLACING -> PLACED | PAID_NOT_FULFILLED (docs/API_CONTRACT.md section 4).
--   PAID_PLACING = paid, the ERP has not answered (shown as "confirming"; retried). PAID_NOT_FULFILLED = paid, the ERP refused for stock/SKU (refund by hand).
--   PLACING, FAILED and UNCONFIRMED belong to the cash-on-delivery path and are never written while COD is off.

CREATE TABLE IF NOT EXISTS `shop_orders` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `order_no` VARCHAR(20) NOT NULL,
    `customer_id` INT NOT NULL,
    `idempotency_key` VARCHAR(64) NOT NULL,
    `payment_method` VARCHAR(12) NOT NULL DEFAULT 'RAZORPAY',
    `status` VARCHAR(24) NOT NULL,
    `items_total_paise` INT NOT NULL,
    `tax_paise` INT NOT NULL DEFAULT 0,
    `total_paise` INT NOT NULL,
    `ship_name` VARCHAR(80) NOT NULL,
    `ship_phone` CHAR(10) NOT NULL,
    `ship_house` VARCHAR(120) NOT NULL,
    `ship_street` VARCHAR(160) NOT NULL,
    `ship_city` VARCHAR(60) NOT NULL,
    `ship_state` VARCHAR(60) NOT NULL,
    `ship_pincode` CHAR(6) NOT NULL,
    `erp_order_id` INT NULL,
    `erp_status` VARCHAR(40) NULL,
    `failure_code` VARCHAR(40) NULL,
    `failed_skus` TEXT NULL,
    `attempts` INT NOT NULL DEFAULT 0,
    `payment_provider` VARCHAR(20) NULL,
    `payment_ref` VARCHAR(40) NULL,
    `paid_amount_paise` INT NULL,
    `paid_at` DATETIME(3) NULL,
    `razorpay_order_id` VARCHAR(40) NULL,
    `razorpay_key_tag` VARCHAR(8) NULL,
    `razorpay_order_at` DATETIME(3) NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `placed_at` DATETIME(3) NULL,
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_shop_orders_order_no`(`order_no`),
    UNIQUE INDEX `uq_shop_orders_customer_key`(`customer_id`, `idempotency_key`),
    UNIQUE INDEX `uq_shop_orders_payment_ref`(`payment_ref`),
    UNIQUE INDEX `uq_shop_orders_razorpay_order`(`razorpay_order_id`),
    INDEX `idx_shop_orders_customer_created`(`customer_id`, `created_at`, `id`),
    INDEX `idx_shop_orders_status`(`status`, `paid_at`),
    CONSTRAINT `shop_orders_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shop_order_items` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `order_id` INT NOT NULL,
    `sku` VARCHAR(60) NOT NULL,
    `name` VARCHAR(200) NOT NULL,
    `quantity` INT NOT NULL,
    `unit_price_paise` INT NOT NULL,

    PRIMARY KEY (`id`),
    INDEX `idx_shop_order_items_order`(`order_id`),
    CONSTRAINT `shop_order_items_order_id_fkey` FOREIGN KEY (`order_id`) REFERENCES `shop_orders`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Every Razorpay order id ever issued for an order. shop_orders.razorpay_order_id is only the current one; a payment that arrives late on a
-- replaced id still finds its order here.
CREATE TABLE IF NOT EXISTS `shop_razorpay_orders` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `order_id` INT NOT NULL,
    `razorpay_order_id` VARCHAR(40) NOT NULL,
    `amount_paise` INT NOT NULL,
    `key_tag` VARCHAR(8) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_shop_razorpay_orders_rzp`(`razorpay_order_id`),
    INDEX `idx_shop_razorpay_orders_order`(`order_id`),
    CONSTRAINT `shop_razorpay_orders_order_id_fkey` FOREIGN KEY (`order_id`) REFERENCES `shop_orders`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 006_google_identities.sql =====
-- Google sign-in: the sign-in identities linked to an account (same table as the Node API's shop_customer_identities).
-- MySQL 8, InnoDB, utf8mb4. Safe to run twice.

CREATE TABLE IF NOT EXISTS `shop_customer_identities` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `provider` VARCHAR(20) NOT NULL,
    `provider_user_id` VARCHAR(191) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    UNIQUE INDEX `uq_shop_identities_provider_user`(`provider`, `provider_user_id`),
    INDEX `idx_shop_identities_customer`(`customer_id`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_identities_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
-- ===== 007_mail_events.sql =====
-- Emails sent once per event: a row is the claim on one event key (for example welcome:12). MySQL 8, InnoDB, utf8mb4. Safe to run twice.

CREATE TABLE IF NOT EXISTS `shop_mail_events` (
    `event_key` VARCHAR(120) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (`event_key`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 008_consent_numbers.sql =====
-- Marketing consent (DPDP / TRAI) and verified delivery numbers. MySQL 8, InnoDB, utf8mb4. All times are UTC. Safe to run twice.
--
-- shop_consent_log: one row per CHANGE of one channel (sms | whatsapp | email); the newest row of a channel is the current answer. The row keeps when,
-- from which page (signup | address | checkout | account | unsubscribe) and from which IP address the customer said yes or no, as proof of consent.
-- shop_verified_numbers: a 10-digit mobile number the customer proved with a code (verified_at). otp_passed_at is the last code entered for an ORDER
-- (ORDER_OTP=cod|always); the order that uses it clears it.

CREATE TABLE IF NOT EXISTS `shop_consent_log` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `channel` VARCHAR(10) NOT NULL,
    `granted` TINYINT(1) NOT NULL,
    `source` VARCHAR(12) NOT NULL,
    `ip` VARCHAR(45) NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    INDEX `idx_shop_consent_customer`(`customer_id`, `channel`, `id`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_consent_log_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shop_verified_numbers` (
    `customer_id` INT NOT NULL,
    `mobile` CHAR(10) NOT NULL,
    `verified_at` DATETIME(3) NOT NULL,
    `otp_passed_at` DATETIME(3) NULL,

    PRIMARY KEY (`customer_id`, `mobile`),
    CONSTRAINT `shop_verified_numbers_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 009_shipments.sql =====
-- DL-prep: the Delhivery shipment of an order, on the order row itself, so an order can never have two shipments. MySQL 8. Safe to run twice
-- (each column / index is added only when it is missing). All times are UTC.
--
-- awb: the waybill number Delhivery gave (UNIQUE: one waybill belongs to one order); courier: "Delhivery".
-- shipment_status: NULL (no shipment yet) | creating (a request is in flight: shipment_claimed_at says since when) | failed (will be retried) | review (may be booked: check by hand)
--   | created | packed | shipped | out | delivered | rto. shipment_attempts counts create requests; shipment_error is a short reason, never customer data.
-- last_tracked_at: the last tracking poll that read this waybill.

SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'awb');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `awb` VARCHAR(40) NULL, ADD COLUMN `courier` VARCHAR(40) NULL, ADD COLUMN `shipment_status` VARCHAR(12) NULL, ADD COLUMN `shipment_attempts` INT NOT NULL DEFAULT 0, ADD COLUMN `shipment_error` VARCHAR(160) NULL, ADD COLUMN `shipment_claimed_at` DATETIME(3) NULL, ADD COLUMN `last_tracked_at` DATETIME(3) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

SET @pf_idx := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND INDEX_NAME = 'shop_orders_awb_key');
SET @pf_sql := IF(@pf_idx = 0, 'ALTER TABLE `shop_orders` ADD UNIQUE INDEX `shop_orders_awb_key`(`awb`), ADD INDEX `idx_shop_orders_shipment`(`shipment_status`, `last_tracked_at`)', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- ===== 010_terms_acceptance.sql =====
-- FIX1: proof of sign-up consent (DPDP). One row per document ('terms' | 'privacy') the customer accepted at sign-up, with the policy version
-- (POLICY_VERSION), the time (UTC), the 18+ confirmation and a keyed fingerprint of the client address (never the raw IP). Safe to run twice.

CREATE TABLE IF NOT EXISTS `shop_terms_acceptance` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `doc` VARCHAR(10) NOT NULL,
    `version` VARCHAR(20) NOT NULL,
    `adult` TINYINT(1) NOT NULL,
    `accepted_at` DATETIME(3) NOT NULL,
    `ip_hash` CHAR(64) NULL,
    `method` VARCHAR(10) NULL,

    INDEX `idx_shop_terms_customer`(`customer_id`, `doc`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_terms_acceptance_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 011_order_item_tax.sql =====
-- FIX3: prices include GST. The GST inside each order line (paise), saved at checkout so the receipt shows CGST + SGST (Telangana) or IGST
-- as the sum of its lines. Orders made before this have 0 here: their receipts show the order's total GST only. Safe to run twice.
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_order_items' AND COLUMN_NAME = 'tax_paise');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_order_items` ADD COLUMN `tax_paise` INT NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE fix3 FROM @sql;
EXECUTE fix3;
DEALLOCATE PREPARE fix3;

-- ===== 012_receipt_email.sql =====
-- SF4: an order-only address for the order email when the account has no email (typed at checkout, never saved to the account). Safe to run twice.
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'receipt_email');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `receipt_email` VARCHAR(254) NULL', 'SELECT 1');
PREPARE sf4 FROM @sql;
EXECUTE sf4;
DEALLOCATE PREPARE sf4;

-- SF32: product reviews. One review per order item; written only after delivery (shipment_status = 'delivered'), by the order's customer.
-- status: pending (new or edited) | approved (shown on the product page) | rejected. Approval is set in the database for now. Safe to run twice.
CREATE TABLE IF NOT EXISTS `shop_reviews` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `order_item_id` INT NOT NULL,
    `sku` VARCHAR(60) NOT NULL,
    `customer_id` INT NOT NULL,
    `stars` TINYINT NOT NULL,
    `text` VARCHAR(500) NOT NULL DEFAULT '',
    `status` VARCHAR(10) NOT NULL DEFAULT 'pending',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_shop_reviews_order_item`(`order_item_id`),
    INDEX `idx_shop_reviews_sku_status`(`sku`, `status`, `created_at`),
    INDEX `idx_shop_reviews_customer`(`customer_id`),
    CONSTRAINT `shop_reviews_stars_check` CHECK (`stars` BETWEEN 1 AND 5),
    CONSTRAINT `shop_reviews_status_check` CHECK (`status` IN ('pending', 'approved', 'rejected')),
    CONSTRAINT `shop_reviews_order_item_fkey` FOREIGN KEY (`order_item_id`) REFERENCES `shop_order_items`(`id`) ON DELETE CASCADE,
    CONSTRAINT `shop_reviews_customer_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- SF34: coupons, used only with COUPONS_ENABLED=true. Safe to run twice.
-- On hold until the ERP order API accepts a discount: today the ERP prices SKUs itself, so a paid amount below its total is flagged for review.
-- Agreed for later: the discount is split pro-rata by line value (integer paise, the leftover paisa on the largest line) and GST is recalculated per line.
CREATE TABLE IF NOT EXISTS `shop_coupons` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(30) NOT NULL,                 -- stored uppercase
    `kind` VARCHAR(8) NOT NULL,                  -- percent | flat
    `value` INT NOT NULL,                        -- percent: basis points (1000 = 10%), flat: paise
    `min_order_paise` INT NOT NULL DEFAULT 0,
    `max_discount_paise` INT NULL,               -- NULL = no cap
    `starts_at` DATETIME(3) NULL,
    `ends_at` DATETIME(3) NULL,
    `total_limit` INT NULL,                      -- NULL = unlimited
    `per_customer_limit` INT NULL,
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `erp_id` VARCHAR(40) NULL,
    `synced_at` DATETIME(3) NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_shop_coupons_code`(`code`),
    UNIQUE INDEX `uq_shop_coupons_erp`(`erp_id`),
    CONSTRAINT `shop_coupons_kind_check` CHECK (`kind` IN ('percent', 'flat')),
    CONSTRAINT `shop_coupons_value_check` CHECK (`value` > 0 AND (`kind` = 'flat' OR `value` <= 10000)),
    CONSTRAINT `shop_coupons_money_check` CHECK (`min_order_paise` >= 0 AND (`max_discount_paise` IS NULL OR `max_discount_paise` > 0))
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- One row per order that used a coupon (claimed in the same transaction that creates the order). One coupon per order.
CREATE TABLE IF NOT EXISTS `shop_coupon_uses` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `coupon_id` INT NOT NULL,
    `customer_id` INT NOT NULL,
    `order_id` INT NOT NULL,
    `discount_paise` INT NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_shop_coupon_uses_order`(`order_id`),
    INDEX `idx_shop_coupon_uses_coupon_customer`(`coupon_id`, `customer_id`),
    CONSTRAINT `shop_coupon_uses_discount_check` CHECK (`discount_paise` > 0),
    CONSTRAINT `shop_coupon_uses_coupon_fkey` FOREIGN KEY (`coupon_id`) REFERENCES `shop_coupons`(`id`),
    CONSTRAINT `shop_coupon_uses_customer_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`),
    CONSTRAINT `shop_coupon_uses_order_fkey` FOREIGN KEY (`order_id`) REFERENCES `shop_orders`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- The discount on the order (total_paise is already after it) and on each line (its tax_paise is the GST on the discounted line).
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'discount_paise');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `discount_paise` INT NOT NULL DEFAULT 0, ADD COLUMN `coupon_code` VARCHAR(30) NULL', 'SELECT 1');
PREPARE sf34o FROM @sql;
EXECUTE sf34o;
DEALLOCATE PREPARE sf34o;
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_order_items' AND COLUMN_NAME = 'discount_paise');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_order_items` ADD COLUMN `discount_paise` INT NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE sf34i FROM @sql;
EXECUTE sf34i;
DEALLOCATE PREPARE sf34i;

-- P4: order lines keep the photo and the website title the customer saw at order time, and online orders get a GST tax invoice number.
-- Series PFO/<FY>/<5 digits> (FY = April to March, e.g. PFO/26-27/00001), given once when the payment is confirmed, never reused. Safe to run twice.
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_order_items' AND COLUMN_NAME = 'image_path');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_order_items` ADD COLUMN `image_path` VARCHAR(300) NULL, ADD COLUMN `online_title` VARCHAR(200) NULL', 'SELECT 1');
PREPARE p4a FROM @sql;
EXECUTE p4a;
DEALLOCATE PREPARE p4a;

-- the last number given per financial year (row locked while the next one is taken)
CREATE TABLE IF NOT EXISTS `shop_invoice_series` (
    `fy` CHAR(5) NOT NULL,                       -- "26-27"
    `last_no` INT NOT NULL,
    PRIMARY KEY (`fy`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- one invoice per order, one order per invoice number
CREATE TABLE IF NOT EXISTS `shop_invoices` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `order_id` INT NOT NULL,
    `invoice_no` VARCHAR(20) NOT NULL,
    `issued_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_shop_invoices_order`(`order_id`),
    UNIQUE INDEX `uq_shop_invoices_no`(`invoice_no`),
    CONSTRAINT `shop_invoices_order_id_fkey` FOREIGN KEY (`order_id`) REFERENCES `shop_orders`(`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 017_back_in_stock.sql =====
-- p11b C4/C6: "Notify me" for a sold-out product / colour. Safe to run twice (new table only, nothing dropped or changed).
-- One row per email + SKU + colour (colour_id 0 = a product without colours). notified_at set when the restock email went out;
-- signing up again after that re-arms the same row.
CREATE TABLE IF NOT EXISTS `shop_stock_alerts` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `email` VARCHAR(254) NOT NULL,
    `sku` VARCHAR(80) NOT NULL,
    `colour_id` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `notified_at` DATETIME(3) NULL,

    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_shop_stock_alerts`(`email`, `sku`, `colour_id`),
    INDEX `idx_shop_stock_alerts_pending`(`sku`, `colour_id`, `notified_at`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ===== 018_shipping.sql =====
-- p12: the delivery charge and the Shiprocket order of an order. MySQL 8. Safe to run twice (each column is added only when it is missing).
-- shipping_paise: the delivery charge paid with the order (SHIPPING_FLAT below FREE_SHIPPING_MIN after coupon, else 0); total_paise includes it.
-- sr_order_id / sr_shipment_id: Shiprocket's ids from "create adhoc order" (no waybill until a courier is assigned in the Shiprocket panel).

SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'shipping_paise');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `shipping_paise` INT NOT NULL DEFAULT 0, ADD COLUMN `sr_order_id` VARCHAR(20) NULL, ADD COLUMN `sr_shipment_id` VARCHAR(20) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- ===== 019_shipment_events.sql =====
-- p16: the date of each delivery step the ERP reports (packed / shipped / out / delivered), JSON {"step": unix seconds}. Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'shipment_events');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `shipment_events` VARCHAR(400) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- p23e: newsletter sign-ups (020_newsletter.sql)
CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `email` VARCHAR(254) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `ip_hash` CHAR(64) NOT NULL,
    `source` VARCHAR(40) NOT NULL DEFAULT 'home',
    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_newsletter_email`(`email`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- p26: AI try-on usage, no images (021_tryon_usage.sql)
CREATE TABLE IF NOT EXISTS `tryon_usage` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `customer_id` BIGINT NOT NULL,
    `product_sku` VARCHAR(80) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `success` TINYINT(1) NOT NULL,
    `model` VARCHAR(40) NOT NULL,
    `ms` INT NOT NULL,

    PRIMARY KEY (`id`),
    INDEX `idx_tryon_customer`(`customer_id`, `success`),
    INDEX `idx_tryon_day`(`success`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- p28: ERP reservation release state (022_erp_cancel.sql)
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'erp_cancel');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `erp_cancel` VARCHAR(10) NULL, ADD COLUMN `erp_cancel_attempts` SMALLINT NOT NULL DEFAULT 0', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- GOLIVE2: automatic out-of-stock refund state (023_auto_refund.sql)
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'refund_state');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `refund_state` VARCHAR(10) NULL, ADD COLUMN `refund_ref` VARCHAR(40) NULL, ADD COLUMN `refund_tries` SMALLINT NOT NULL DEFAULT 0, ADD COLUMN `refund_started_at` DATETIME(3) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- ===== 024_notify_mobile.sql =====
-- v54g: "Notify me" by email OR mobile (+91XXXXXXXXXX). Email becomes optional, one row per mobile + SKU + colour. SMS is sent later (DLT). Safe to run twice.
ALTER TABLE `shop_stock_alerts` MODIFY `email` VARCHAR(254) NULL;
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_stock_alerts' AND COLUMN_NAME = 'mobile');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_stock_alerts` ADD COLUMN `mobile` VARCHAR(16) NULL AFTER `email`, ADD UNIQUE INDEX `uq_shop_stock_alerts_mobile`(`mobile`, `sku`, `colour_id`)', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- ===== 025_cod.sql =====
-- COD-1: cash on delivery. cod_fee_paise = the COD fee inside total_paise (0 = none). Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'cod_fee_paise');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `cod_fee_paise` INT NOT NULL DEFAULT 0 AFTER `shipping_paise`', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

-- ===== 026_review_moderation.sql =====
-- REV-1: who moderated a review, when, and the optional reject reason (the admin page /admin/reviews). Needs 014. Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_reviews' AND COLUMN_NAME = 'moderated_by');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_reviews` ADD COLUMN `moderated_by` VARCHAR(60) NULL, ADD COLUMN `moderated_at` DATETIME(3) NULL, ADD COLUMN `reject_reason` VARCHAR(200) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
