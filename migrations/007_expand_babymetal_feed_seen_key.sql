ALTER TABLE `{{prefix}}bot_babymetal_feed_seen`
    MODIFY COLUMN `dedupe_key` VARBINARY(1024) NOT NULL;
