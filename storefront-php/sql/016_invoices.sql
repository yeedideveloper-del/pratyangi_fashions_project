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
