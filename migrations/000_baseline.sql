-- Shared tables that predate the versioned migrations. Existing installations keep their definitions and data.
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_users` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    user_id BIGINT NOT NULL,
    user_first_name VARCHAR(255) NOT NULL DEFAULT '',
    user_last_name VARCHAR(255) NOT NULL DEFAULT '',
    user_username VARCHAR(255) NULL,
    reg_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bot_user (bot_name, user_id),
    KEY idx_bot_username (bot_name, user_username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_settings` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    user_id BIGINT NOT NULL,
    setting VARCHAR(190) NOT NULL,
    value MEDIUMTEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bot_setting (bot_name, user_id, setting)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_state` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    state VARCHAR(255) NOT NULL,
    value LONGTEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bot_state (bot_name, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_messages` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    chat_id BIGINT NOT NULL,
    message_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    reply_to_message_id BIGINT NULL,
    type VARCHAR(64) NULL,
    message MEDIUMTEXT NULL,
    raw LONGTEXT NULL,
    date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bot_message (bot_name, chat_id, message_id),
    KEY idx_chat_date (bot_name, chat_id, date),
    KEY idx_chat_user_messages (bot_name, chat_id, user_id, message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_message_edits` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    chat_id BIGINT NOT NULL,
    message_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    original_message MEDIUMTEXT NULL,
    edited_message MEDIUMTEXT NULL,
    edit_date DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_chat_edits (bot_name, chat_id, edit_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_ai_dialogs` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    chat_id BIGINT NOT NULL,
    message_id BIGINT NULL,
    reply_to_message_id BIGINT NULL,
    role VARCHAR(32) NOT NULL,
    content MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_dialog_message (bot_name, chat_id, message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_wallets` (
    bot_name VARCHAR(100) NOT NULL,
    chat_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    balance_milli BIGINT NOT NULL DEFAULT 0,
    reserved_milli BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (bot_name, chat_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_token_ledger` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    chat_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    amount_milli BIGINT NOT NULL,
    reason VARCHAR(100) NOT NULL,
    ref_type VARCHAR(64) NOT NULL,
    ref_id BIGINT NULL,
    idem_key BINARY(32) NOT NULL,
    meta MEDIUMTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ledger_idem (idem_key),
    KEY idx_ledger_wallet (bot_name, chat_id, user_id),
    KEY idx_ledger_period (bot_name, chat_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{{prefix}}bot_alerts` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(100) NOT NULL,
    bot_user_id BIGINT UNSIGNED NOT NULL,
    guid VARCHAR(255) NOT NULL,
    alert TEXT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_alert_user (bot_name, bot_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
