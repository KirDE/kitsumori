CREATE TABLE IF NOT EXISTS `{{prefix}}bot_spam_rules` (
 `bot_name` VARCHAR(64) NOT NULL,
 `chat_id` BIGINT NOT NULL,
 `rule_id` CHAR(16) NOT NULL,
 `sample_hash` CHAR(64) NOT NULL,
 `sample_json` JSON NOT NULL,
 `enabled` TINYINT NOT NULL,
 `revision` BIGINT NOT NULL DEFAULT 1,
 `created_by` BIGINT NOT NULL,
 `created_at` BIGINT NOT NULL,
 `source_message_id` BIGINT NOT NULL,
 `active_since` BIGINT NOT NULL,
 PRIMARY KEY (`bot_name`,`chat_id`,`rule_id`),
 UNIQUE KEY `spam_sample` (`bot_name`,`chat_id`,`sample_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_spam_rule_audit` (
 `audit_id` CHAR(32) NOT NULL,
 `bot_name` VARCHAR(64) NOT NULL,
 `chat_id` BIGINT NOT NULL,
 `rule_id` CHAR(16) NOT NULL,
 `action` VARCHAR(24) NOT NULL,
 `actor_id` BIGINT NOT NULL,
 `created_at` BIGINT NOT NULL,
 PRIMARY KEY (`audit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_moderation_events` (
 `event_key` CHAR(64) NOT NULL,
 `bot_name` VARCHAR(64) NOT NULL,
 `chat_id` BIGINT NOT NULL,
 `message_id` BIGINT NOT NULL,
 `user_id` BIGINT NOT NULL,
 `rule_id` CHAR(16) NOT NULL,
 `kind` VARCHAR(16) NOT NULL,
 `event_at` BIGINT NOT NULL,
 `details_json` JSON NOT NULL,
 `ban_state` VARCHAR(16) NOT NULL DEFAULT 'pending',
 `delete_state` VARCHAR(16) NOT NULL DEFAULT 'pending',
 `state` VARCHAR(16) NOT NULL DEFAULT 'pending',
 `attempts` INT NOT NULL DEFAULT 0,
 `retry_at` BIGINT NOT NULL DEFAULT 0,
 `result_code` VARCHAR(64) NOT NULL DEFAULT '',
 PRIMARY KEY (`event_key`),
 KEY `spam_pending` (`bot_name`,`chat_id`,`state`,`retry_at`),
 KEY `spam_rule_events` (`bot_name`,`chat_id`,`rule_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_spam_seen` (
 `bot_name` VARCHAR(64) NOT NULL,
 `chat_id` BIGINT NOT NULL,
 `message_id` BIGINT NOT NULL,
 `event_at` BIGINT NOT NULL,
 `update_id` BIGINT NOT NULL,
 `sample_hash` CHAR(64) NOT NULL,
 `seen_at` BIGINT NOT NULL,
 PRIMARY KEY (`bot_name`,`chat_id`,`message_id`),
 KEY `spam_seen_age` (`bot_name`,`chat_id`,`seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
