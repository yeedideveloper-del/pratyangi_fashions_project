-- p16: the date of each delivery step the ERP reports (packed / shipped / out / delivered), JSON {"step": unix seconds}. Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'shipment_events');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `shipment_events` VARCHAR(400) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
