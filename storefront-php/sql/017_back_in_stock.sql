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
