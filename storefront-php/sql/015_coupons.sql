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
