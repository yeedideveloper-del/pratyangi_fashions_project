-- GOLIVE2: automatic refund of a paid order that lost the race for its piece (the ERP said out of stock). refund_state: NULL = none,
-- STARTED = a process is refunding (claimed), DONE = refunded, FAILED = Razorpay refused / unreachable (tools/recover_payments.php retries,
-- it asks Razorpay first, so a lost answer never refunds twice). refund_tries stops retries at 10 (then a person; the owner was alerted). Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'refund_state');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `refund_state` VARCHAR(10) NULL, ADD COLUMN `refund_ref` VARCHAR(40) NULL, ADD COLUMN `refund_tries` SMALLINT NOT NULL DEFAULT 0, ADD COLUMN `refund_started_at` DATETIME(3) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
