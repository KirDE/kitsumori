ALTER TABLE `{{prefix}}bot_messages`
    ADD INDEX IF NOT EXISTS `idx_spam_user_messages` (`bot_name`, `user_id`, `type`);
