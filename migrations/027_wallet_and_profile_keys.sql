-- Upserts need a unique wallet per owner, including installations predating the baseline.
-- Reuse equivalent keys regardless of their name. Duplicate data must fail the migration.
SET @wallet_key_sql = IF(EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = '{{prefix}}bot_wallets' AND non_unique = 0
    GROUP BY index_name
    HAVING GROUP_CONCAT(column_name ORDER BY column_name) = 'bot_name,chat_id,user_id'
), 'DO 0', 'ALTER TABLE `{{prefix}}bot_wallets` ADD UNIQUE KEY uq_wallet_owner (bot_name, chat_id, user_id)');
EXECUTE IMMEDIATE @wallet_key_sql;

SET @ledger_key_sql = IF(EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = '{{prefix}}bot_token_ledger' AND non_unique = 0
    GROUP BY index_name
    HAVING GROUP_CONCAT(column_name ORDER BY column_name) IN ('idem_key', 'bot_name,idem_key')
), 'DO 0', 'ALTER TABLE `{{prefix}}bot_token_ledger` ADD UNIQUE KEY uq_ledger_idem (idem_key)');
EXECUTE IMMEDIATE @ledger_key_sql;

ALTER TABLE `{{prefix}}bot_moderation_events`
    ADD INDEX IF NOT EXISTS idx_profile_history (bot_name, chat_id, user_id, kind, event_at);
