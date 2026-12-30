CREATE TABLE IF NOT EXISTS `{{prefix}}bot_join_requests` (
    `bot_name` VARCHAR(100) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `applicant_id` BIGINT NOT NULL,
    `requested_at` BIGINT NOT NULL,
    `update_id` BIGINT NOT NULL,
    `request_token` CHAR(32) NOT NULL,
    `display_name` VARCHAR(80) NOT NULL,
    `state` VARCHAR(16) NOT NULL,
    PRIMARY KEY (`bot_name`, `chat_id`, `applicant_id`),
    UNIQUE (`bot_name`, `chat_id`, `request_token`),
    KEY `pending_requests` (`bot_name`, `chat_id`, `state`, `requested_at`),
    KEY `request_expiry` (`bot_name`, `requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
