CREATE TABLE IF NOT EXISTS `{{prefix}}bot_memory_entries` (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 bot_name VARCHAR(100) NOT NULL, chat_id BIGINT NOT NULL,
 entry_key CHAR(64) NOT NULL, kind VARCHAR(16) NOT NULL,
 subject_user_id BIGINT NULL, participants MEDIUMTEXT NOT NULL,
 title VARCHAR(255) NOT NULL, content TEXT NOT NULL,
 modality VARCHAR(24) NOT NULL, confidence DOUBLE NOT NULL,
 occurred_at DATETIME NOT NULL, source_max_id BIGINT NOT NULL,
 sources MEDIUMTEXT NOT NULL, embedding MEDIUMTEXT NULL,
 embedding_model VARCHAR(100) NULL, vector_indexed TINYINT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1,
 UNIQUE KEY memory_identity (bot_name,chat_id,entry_key),
 KEY memory_scope (bot_name,chat_id,active,kind,source_max_id),
 KEY memory_subject (bot_name,chat_id,subject_user_id,active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_memory_cursors` (
 bot_name VARCHAR(100) NOT NULL, chat_id BIGINT NOT NULL,
 lane VARCHAR(12) NOT NULL, cursor_id BIGINT NOT NULL DEFAULT 0,
 ceiling_id BIGINT NULL, batches BIGINT NOT NULL DEFAULT 0,
 updated_at DATETIME NOT NULL, usage_json TEXT NULL,
 input_tokens BIGINT NOT NULL DEFAULT 0, output_tokens BIGINT NOT NULL DEFAULT 0, embedding_tokens BIGINT NOT NULL DEFAULT 0,
 PRIMARY KEY (bot_name,chat_id,lane)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_memory_forget` (
 bot_name VARCHAR(100) NOT NULL, chat_id BIGINT NOT NULL,
 user_id BIGINT NOT NULL, before_message_id BIGINT NOT NULL,
 created_at DATETIME NOT NULL,
 PRIMARY KEY (bot_name,chat_id,user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_memory_vector_deletes` (
 bot_name VARCHAR(100) NOT NULL, chat_id BIGINT NOT NULL, entry_key CHAR(64) NOT NULL,
 PRIMARY KEY (bot_name,chat_id,entry_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_memory_suppressed` (
 bot_name VARCHAR(100) NOT NULL, chat_id BIGINT NOT NULL, entry_key CHAR(64) NOT NULL,
 PRIMARY KEY (bot_name,chat_id,entry_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `{{prefix}}bot_memory_suppressed_sources` (
 bot_name VARCHAR(100) NOT NULL, chat_id BIGINT NOT NULL, message_id BIGINT NOT NULL,
 PRIMARY KEY (bot_name,chat_id,message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
