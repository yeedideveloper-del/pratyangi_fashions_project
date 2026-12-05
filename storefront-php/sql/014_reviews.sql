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
