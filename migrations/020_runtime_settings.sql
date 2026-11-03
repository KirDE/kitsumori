CREATE TABLE IF NOT EXISTS {{prefix}}bot_runtime_settings (
    bot_name VARCHAR(190) NOT NULL,
    chat_id BIGINT NOT NULL DEFAULT 0,
    config_json LONGTEXT NOT NULL,
    revision INT NOT NULL DEFAULT 0,
    updated_by BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (bot_name,chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS {{prefix}}bot_runtime_settings_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bot_name VARCHAR(190) NOT NULL,
    chat_id BIGINT NOT NULL,
    revision INT NOT NULL,
    old_json LONGTEXT NOT NULL,
    new_json LONGTEXT NOT NULL,
    actor_id BIGINT NOT NULL,
    changed_at BIGINT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY runtime_revision (bot_name,chat_id,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
