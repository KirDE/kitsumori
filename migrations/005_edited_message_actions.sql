CREATE TABLE IF NOT EXISTS `{{prefix}}bot_edited_message_actions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `action_hash` CHAR(64) NOT NULL,
    `bot_name` VARCHAR(190) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `message_id` BIGINT NOT NULL,
    `action_type` VARCHAR(32) NOT NULL,
    `payload` MEDIUMTEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_edited_message_action` (`action_hash`),
    KEY `idx_edited_message_source` (`bot_name`, `chat_id`, `message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
