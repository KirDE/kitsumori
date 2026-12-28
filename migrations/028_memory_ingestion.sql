ALTER TABLE `{{prefix}}bot_memory_cursors` ADD COLUMN IF NOT EXISTS row_cursor BIGINT UNSIGNED NULL;

CREATE INDEX IF NOT EXISTS idx_memory_ingestion ON `{{prefix}}bot_messages` (bot_name,chat_id,id);

UPDATE `{{prefix}}bot_memory_cursors`
SET row_cursor = (SELECT COALESCE(MAX(id),0) FROM `{{prefix}}bot_messages`)
WHERE lane IN ('live','backfill') AND row_cursor IS NULL;
