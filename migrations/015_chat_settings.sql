CREATE TABLE IF NOT EXISTS `{{prefix}}bot_chat_settings` (
    `bot_name` VARCHAR(64) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `config_json` JSON NOT NULL,
    `revision` BIGINT NOT NULL DEFAULT 0,
    `updated_by` BIGINT NULL,
    `updated_at` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`bot_name`, `chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_chat_settings_audit` (
    `bot_name` VARCHAR(64) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `revision` BIGINT NOT NULL,
    `setting_key` VARCHAR(64) NOT NULL,
    `old_value` TINYINT NOT NULL,
    `new_value` TINYINT NOT NULL,
    `actor_id` BIGINT NOT NULL,
    `changed_at` BIGINT NOT NULL,
    PRIMARY KEY (`bot_name`, `chat_id`, `revision`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
