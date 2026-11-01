ALTER TABLE `{{prefix}}bot_chat_settings_audit`
    MODIFY `old_value` VARCHAR(32) NOT NULL,
    MODIFY `new_value` VARCHAR(32) NOT NULL;
