-- p12: the delivery charge and the Shiprocket order of an order. MySQL 8. Safe to run twice (each column is added only when it is missing).
-- shipping_paise: the delivery charge paid with the order (SHIPPING_FLAT below FREE_SHIPPING_MIN after coupon, else 0); total_paise includes it.
-- sr_order_id / sr_shipment_id: Shiprocket's ids from "create adhoc order" (no waybill until a courier is assigned in the Shiprocket panel).

SET @pf_col := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_orders' AND COLUMN_NAME = 'shipping_paise');
SET @pf_sql := IF(@pf_col = 0, 'ALTER TABLE `shop_orders` ADD COLUMN `shipping_paise` INT NOT NULL DEFAULT 0, ADD COLUMN `sr_order_id` VARCHAR(20) NULL, ADD COLUMN `sr_shipment_id` VARCHAR(20) NULL', 'DO 0');
PREPARE pf_stmt FROM @pf_sql;
EXECUTE pf_stmt;
DEALLOCATE PREPARE pf_stmt;
