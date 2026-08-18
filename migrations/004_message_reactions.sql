CREATE TABLE IF NOT EXISTS `{{prefix}}bot_message_reactions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `bot_name` VARCHAR(190) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `message_id` BIGINT NOT NULL,
    `message_user_id` BIGINT NOT NULL,
    `actor_type` VARCHAR(20) NOT NULL,
    `actor_id` BIGINT NOT NULL,
    `reaction_key` VARCHAR(255) NOT NULL,
    `reaction_json` JSON NULL,
    `awarded_milli` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reaction_state` (`bot_name`, `chat_id`, `message_id`, `actor_type`, `actor_id`, `reaction_key`),
    KEY `idx_reaction_recipient` (`bot_name`, `chat_id`, `message_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_reaction_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_key` CHAR(64) NOT NULL,
    `update_id` BIGINT NOT NULL,
    `bot_name` VARCHAR(190) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `message_id` BIGINT NOT NULL,
    `recipient_user_id` BIGINT NOT NULL,
    `actor_type` VARCHAR(20) NOT NULL,
    `actor_id` BIGINT NOT NULL,
    `reaction_key` VARCHAR(255) NOT NULL,
    `action` VARCHAR(10) NOT NULL,
    `amount_milli` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reaction_event` (`event_key`),
    KEY `idx_reaction_event_period` (`bot_name`, `chat_id`, `created_at`, `action`),
    KEY `idx_reaction_event_recipient` (`recipient_user_id`),
    KEY `idx_reaction_event_actor` (`actor_type`, `actor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
