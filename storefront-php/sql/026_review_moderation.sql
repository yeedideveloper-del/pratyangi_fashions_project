-- REV-1: who moderated a review, when, and the optional reject reason (the admin page /admin/reviews). Needs 014. Safe to run twice.
SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_reviews' AND COLUMN_NAME = 'moderated_by');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_reviews` ADD COLUMN `moderated_by` VARCHAR(60) NULL, ADD COLUMN `moderated_at` DATETIME(3) NULL, ADD COLUMN `reject_reason` VARCHAR(200) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
