CREATE TABLE IF NOT EXISTS `{{prefix}}bot_guard_messages` (
 `bot_name` VARCHAR(64) NOT NULL,
 `chat_id` BIGINT NOT NULL,
 `message_id` BIGINT NOT NULL,
 `bot_id` BIGINT NOT NULL,
 `actor_id` BIGINT NOT NULL,
 `event_at` BIGINT NOT NULL,
 `state` VARCHAR(16) NOT NULL DEFAULT 'pending',
 `attempts` INT NOT NULL DEFAULT 0,
 `retry_at` BIGINT NOT NULL DEFAULT 0,
 `result_code` VARCHAR(64) NOT NULL DEFAULT '',
 PRIMARY KEY (`bot_name`,`chat_id`,`message_id`),
 KEY `guest_pending` (`bot_name`,`chat_id`,`state`,`retry_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_spam_first_seen` (
 `bot_name` VARCHAR(64) NOT NULL,
 `user_id` BIGINT NOT NULL,
 `seen_at` BIGINT NOT NULL,
 PRIMARY KEY (`bot_name`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
