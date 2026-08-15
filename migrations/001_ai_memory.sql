ALTER TABLE `{{prefix}}bot_ai_dialogs`
    ADD COLUMN IF NOT EXISTS `conversation_id` BIGINT NULL AFTER `chat_id`,
    ADD COLUMN IF NOT EXISTS `user_id` BIGINT NULL AFTER `conversation_id`,
    ADD INDEX IF NOT EXISTS `idx_ai_conversation` (`bot_name`, `chat_id`, `conversation_id`, `id`);

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_ai_conversations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `bot_name` VARCHAR(100) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `conversation_id` BIGINT NOT NULL,
    `summary` TEXT NULL,
    `summarized_through_id` BIGINT UNSIGNED NULL,
    `last_activity` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_conversation` (`bot_name`, `chat_id`, `conversation_id`),
    KEY `idx_ai_conversation_activity` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_ai_user_memory` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `bot_name` VARCHAR(100) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `user_id` BIGINT NOT NULL,
    `memory` TEXT NOT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_user_memory` (`bot_name`, `chat_id`, `user_id`),
    KEY `idx_ai_user_memory_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;