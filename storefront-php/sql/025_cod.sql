-- COD-1: cash on delivery. cod_fee_paise = the COD fee inside total_paise (0 = none). Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'cod_fee_paise');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `cod_fee_paise` INT NOT NULL DEFAULT 0 AFTER `shipping_paise`', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
