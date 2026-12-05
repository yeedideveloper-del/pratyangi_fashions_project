-- p23e: newsletter sign-ups from the home page (email only; no mail is sent from this list yet). Safe to run twice (new table only).
-- ip_hash = sha256 of the client address (never the address itself); source = where the form sat (home).
CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `email` VARCHAR(254) NOT NULL,
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `ip_hash` CHAR(64) NOT NULL,
    `source` VARCHAR(40) NOT NULL DEFAULT 'home',

    PRIMARY KEY (`id`),
    UNIQUE INDEX `uq_newsletter_email`(`email`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
