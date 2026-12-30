-- utf8mb4_unicode_ci compares many distinct emoji as equal. Retain all active
-- rows and the existing composite identity, but compare the Telegram key exactly.
ALTER TABLE `{{prefix}}bot_message_reactions`
    MODIFY COLUMN reaction_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
