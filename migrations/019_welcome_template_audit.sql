ALTER TABLE `{{prefix}}bot_chat_settings_audit`
    MODIFY `old_value` TEXT NOT NULL,
    MODIFY `new_value` TEXT NOT NULL;
