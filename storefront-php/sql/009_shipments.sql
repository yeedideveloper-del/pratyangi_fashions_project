-- DL-prep: the Delhivery shipment of an order, on the order row itself, so an order can never have two shipments. MySQL 8. Safe to run twice
-- (each column / index is added only when it is missing). All times are UTC.
--
-- awb: the waybill number Delhivery gave (UNIQUE: one waybill belongs to one order); courier: "Delhivery".
-- shipment_status: NULL (no shipment yet) | creating (a request is in flight: shipment_claimed_at says since when) | failed (will be retried) | review (may be booked: check by hand)
--   | created | packed | shipped | out | delivered | rto. shipment_attempts counts create requests; shipment_error is a short reason, never customer data.
-- last_tracked_at: the last tracking poll that read this waybill.

SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'awb');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `awb` VARCHAR(40) NULL, ADD COLUMN `courier` VARCHAR(40) NULL, ADD COLUMN `shipment_status` VARCHAR(12) NULL, ADD COLUMN `shipment_attempts` INT NOT NULL DEFAULT 0, ADD COLUMN `shipment_error` VARCHAR(160) NULL, ADD COLUMN `shipment_claimed_at` DATETIME(3) NULL, ADD COLUMN `last_tracked_at` DATETIME(3) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;

SET @pf_idx := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND INDEX_NAME = 'shop_orders_awb_key');
SET @pf_sql := IF(@pf_idx = 0, 'ALTER TABLE `shop_orders` ADD UNIQUE INDEX `shop_orders_awb_key`(`awb`), ADD INDEX `idx_shop_orders_shipment`(`shipment_status`, `last_tracked_at`)', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
