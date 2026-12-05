-- p28: releasing the ERP's reservation when a paid order is refunded. erp_cancel: NULL = nothing to do, PENDING = ask the ERP (retried by tools/recover_payments.php),
-- DONE = released, MANUAL = a person must handle it (ERP order already packed, or the ERP could not be reached after the maximum tries). Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'erp_cancel');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `erp_cancel` VARCHAR(10) NULL, ADD COLUMN `erp_cancel_attempts` SMALLINT NOT NULL DEFAULT 0', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
