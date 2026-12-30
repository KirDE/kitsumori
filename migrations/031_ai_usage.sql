CREATE TABLE IF NOT EXISTS `{{prefix}}bot_ai_usage_locks` (
    `bot_name` VARCHAR(100) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_ai_usage` (
    `bot_name` VARCHAR(100) NOT NULL,
    `request_key` CHAR(64) NOT NULL,
    `reserved_at` BIGINT NOT NULL,
    `utc_day` CHAR(10) NOT NULL,
    `chat_id` BIGINT NOT NULL,
    `feature` VARCHAR(64) NOT NULL,
    `model` VARCHAR(190) NOT NULL,
    `state` VARCHAR(10) NOT NULL,
    `accounted_tokens` BIGINT NOT NULL,
    `input_tokens` BIGINT NULL,
    `output_tokens` BIGINT NULL,
    `total_tokens` BIGINT NULL,
    PRIMARY KEY (`bot_name`, `request_key`),
    KEY `quota` (`bot_name`, `utc_day`, `chat_id`),
    KEY `usage_period` (`bot_name`, `reserved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
