-- p26: AI try-on usage. One row per try: who, which saree, when, did it work, which model, how long. NO images are ever stored.
-- Tries left per customer and the site's daily limit are counted from the success = 1 rows. Safe to run twice (new table only).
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
