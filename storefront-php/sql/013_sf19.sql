-- SF19: how a sign-up accepted the Terms/Privacy ('email' box, 'google' note under the Google button, 'mobile' box). Safe to run twice.
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_terms_acceptance' AND COLUMN_NAME = 'method');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_terms_acceptance` ADD COLUMN `method` VARCHAR(10) NULL', 'SELECT 1');
PREPARE sf19 FROM @sql;
EXECUTE sf19;
DEALLOCATE PREPARE sf19;

-- SF19-7: a gift address/order (another person receives it): no OTP to the receiver's number, never cash on delivery.
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_customer_addresses' AND COLUMN_NAME = 'is_gift');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_customer_addresses` ADD COLUMN `is_gift` TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE sf19a FROM @sql;
EXECUTE sf19a;
DEALLOCATE PREPARE sf19a;
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'is_gift');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `is_gift` TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE sf19o FROM @sql;
EXECUTE sf19o;
DEALLOCATE PREPARE sf19o;
