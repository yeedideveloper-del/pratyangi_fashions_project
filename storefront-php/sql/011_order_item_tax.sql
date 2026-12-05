-- FIX3: prices include GST. The GST inside each order line (paise), saved at checkout so the receipt shows CGST + SGST (Telangana) or IGST
-- as the sum of its lines. Orders made before this have 0 here: their receipts show the order's total GST only. Safe to run twice.
SET @have := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shop_order_items' AND COLUMN_NAME = 'tax_paise');
SET @sql := IF(@have = 0, 'ALTER TABLE `shop_order_items` ADD COLUMN `tax_paise` INT NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE fix3 FROM @sql;
EXECUTE fix3;
DEALLOCATE PREPARE fix3;
