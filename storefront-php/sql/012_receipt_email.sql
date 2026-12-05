-- SF4: an order-only address for the order email when the account has no email (typed at checkout, never saved to the account). Safe to run twice.
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'receipt_email');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `receipt_email` VARCHAR(254) NULL', 'SELECT 1');
PREPARE sf4 FROM @sql;
EXECUTE sf4;
DEALLOCATE PREPARE sf4;
