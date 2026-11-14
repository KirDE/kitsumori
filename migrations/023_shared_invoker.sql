ALTER TABLE `{{prefix}}bot_babymetal_feed_seen` ADD COLUMN IF NOT EXISTS `bot_name` VARCHAR(100) NOT NULL DEFAULT '';
ALTER TABLE `{{prefix}}bot_babymetal_feed_seen` DROP PRIMARY KEY, ADD PRIMARY KEY (`bot_name`,`dedupe_key`);
ALTER TABLE `{{prefix}}bot_alerts` ADD COLUMN IF NOT EXISTS `bot_name` VARCHAR(100) NOT NULL DEFAULT '';
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_platform_jobs` (
 `bot_name` VARCHAR(100) NOT NULL,
 `job_key` VARCHAR(100) NOT NULL,
 `slot` BIGINT NOT NULL,
 `script` VARCHAR(100) NOT NULL,
 `args_json` TEXT NOT NULL,
 `state` VARCHAR(16) NOT NULL DEFAULT 'pending',
 `attempts` INT NOT NULL DEFAULT 0,
 `retry_at` BIGINT NOT NULL DEFAULT 0,
 `finished_at` BIGINT NULL,
 PRIMARY KEY (`bot_name`,`job_key`,`slot`),
 KEY `platform_pending` (`state`,`retry_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
