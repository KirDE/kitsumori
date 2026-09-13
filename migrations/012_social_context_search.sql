ALTER TABLE `{{prefix}}bot_messages`
    ADD FULLTEXT INDEX IF NOT EXISTS `ft_bot_messages_message` (`message`);
