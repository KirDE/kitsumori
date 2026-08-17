ALTER TABLE `{{prefix}}bot_messages`
    ADD COLUMN IF NOT EXISTS `sender_tag` VARCHAR(255) NULL AFTER `message`;
