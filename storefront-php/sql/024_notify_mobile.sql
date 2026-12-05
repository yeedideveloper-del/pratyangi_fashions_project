-- v54g: "Notify me" by email OR mobile (+91XXXXXXXXXX). Email becomes optional, one row per mobile + SKU + colour. SMS is sent later (DLT). Safe to run twice.
ALTER TABLE `shop_stock_alerts` MODIFY `email` VARCHAR(254) NULL;
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_stock_alerts' AND COLUMN_NAME = 'mobile');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_stock_alerts` ADD COLUMN `mobile` VARCHAR(16) NULL AFTER `email`, ADD UNIQUE INDEX `uq_shop_stock_alerts_mobile`(`mobile`, `sku`, `colour_id`)', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
