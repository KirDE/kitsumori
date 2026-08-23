CREATE TABLE IF NOT EXISTS `{{prefix}}bot_babymetal_feed_seen` (
    `dedupe_key` CHAR(40) NOT NULL,
    `first_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`dedupe_key`),
    KEY `idx_babymetal_feed_seen_at` (`first_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
