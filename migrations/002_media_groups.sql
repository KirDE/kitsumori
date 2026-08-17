ALTER TABLE `{{prefix}}bot_messages`
    ADD COLUMN IF NOT EXISTS `media_group_id` VARCHAR(100) NULL AFTER `message`,
    ADD INDEX IF NOT EXISTS `idx_bot_messages_media_group` (`bot_name`, `chat_id`, `media_group_id`, `message_id`);
