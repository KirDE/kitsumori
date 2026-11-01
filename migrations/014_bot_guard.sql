CREATE TABLE IF NOT EXISTS `{{prefix}}bot_guard_chats` (
    `bot_name` VARCHAR(64) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'unknown',
    `can_restrict` TINYINT NOT NULL DEFAULT 0,
    `checked_at` BIGINT NOT NULL DEFAULT 0,
    `notified_at` BIGINT NOT NULL DEFAULT 0,
    `notice_bots` INT NOT NULL DEFAULT 0,
    `notice_users` INT NOT NULL DEFAULT 0,
    `notice_errors` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`bot_name`, `chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_guard_joins` (
    `bot_name` VARCHAR(64) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `bot_id` BIGINT NOT NULL,
    `event_at` BIGINT NOT NULL,
    `actor_id` BIGINT NOT NULL,
    `decision` VARCHAR(24) NOT NULL DEFAULT 'pending',
    `retry_at` BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (`bot_name`, `chat_id`, `bot_id`, `event_at`),
    KEY `guard_actor_window` (`bot_name`, `chat_id`, `actor_id`, `event_at`),
    KEY `guard_pending_joins` (`bot_name`, `decision`, `retry_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_guard_actions` (
    `action_key` CHAR(64) NOT NULL,
    `bot_name` VARCHAR(64) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `target_id` BIGINT NOT NULL,
    `actor_id` BIGINT NOT NULL,
    `event_at` BIGINT NOT NULL,
    `kind` VARCHAR(16) NOT NULL,
    `state` VARCHAR(16) NOT NULL DEFAULT 'pending',
    `attempts` INT NOT NULL DEFAULT 0,
    `retry_at` BIGINT NOT NULL DEFAULT 0,
    `result_code` VARCHAR(64) NOT NULL DEFAULT '',
    PRIMARY KEY (`action_key`),
    KEY `guard_pending_actions` (`bot_name`, `chat_id`, `state`, `retry_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
