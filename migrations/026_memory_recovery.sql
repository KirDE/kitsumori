CREATE INDEX IF NOT EXISTS idx_message_edit_latest
    ON `{{prefix}}bot_message_edits` (bot_name, chat_id, message_id, edit_date, id);

ALTER TABLE `{{prefix}}bot_memory_cursors` ADD COLUMN IF NOT EXISTS parse_failures INT NOT NULL DEFAULT 0;
ALTER TABLE `{{prefix}}bot_memory_cursors` ADD COLUMN IF NOT EXISTS skipped_messages BIGINT NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_memory_skipped` (
    bot_name VARCHAR(100) NOT NULL,
    chat_id BIGINT NOT NULL,
    lane VARCHAR(12) NOT NULL,
    message_id BIGINT NOT NULL,
    attempts INT NOT NULL,
    skipped_at DATETIME NOT NULL,
    PRIMARY KEY (bot_name, chat_id, message_id, lane)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
