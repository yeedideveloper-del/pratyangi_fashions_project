-- FIX1: proof of sign-up consent (DPDP). One row per document ('terms' | 'privacy') the customer accepted at sign-up, with the policy version
-- (POLICY_VERSION), the time (UTC), the 18+ confirmation and a keyed fingerprint of the client address (never the raw IP). Safe to run twice.

CREATE TABLE IF NOT EXISTS `shop_terms_acceptance` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `customer_id` INT NOT NULL,
    `doc` VARCHAR(10) NOT NULL,
    `version` VARCHAR(20) NOT NULL,
    `adult` TINYINT(1) NOT NULL,
    `accepted_at` DATETIME(3) NOT NULL,
    `ip_hash` CHAR(64) NULL,

    INDEX `idx_shop_terms_customer`(`customer_id`, `doc`),
    PRIMARY KEY (`id`),
    CONSTRAINT `shop_terms_acceptance_customer_id_fkey` FOREIGN KEY (`customer_id`) REFERENCES `shop_customers`(`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
