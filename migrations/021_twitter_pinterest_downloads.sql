START TRANSACTION;

INSERT INTO {{prefix}}bot_runtime_settings_audit
    (bot_name,chat_id,revision,old_json,new_json,actor_id,changed_at)
SELECT bot_name,chat_id,revision+1,config_json,
    JSON_SET(config_json,
        '$.features.media_twitter', IF(JSON_CONTAINS_PATH(config_json,'one','$.features.media_twitter'),JSON_EXTRACT(config_json,'$.features.media_twitter'),JSON_EXTRACT('true','$')),
        '$.features.media_pinterest', IF(JSON_CONTAINS_PATH(config_json,'one','$.features.media_pinterest'),JSON_EXTRACT(config_json,'$.features.media_pinterest'),JSON_EXTRACT('true','$'))),
    0,UNIX_TIMESTAMP()
FROM {{prefix}}bot_runtime_settings
WHERE chat_id=0 AND (NOT JSON_CONTAINS_PATH(config_json,'one','$.features.media_twitter') OR NOT JSON_CONTAINS_PATH(config_json,'one','$.features.media_pinterest'));

UPDATE {{prefix}}bot_runtime_settings
SET config_json=JSON_SET(config_json,
        '$.features.media_twitter', IF(JSON_CONTAINS_PATH(config_json,'one','$.features.media_twitter'),JSON_EXTRACT(config_json,'$.features.media_twitter'),JSON_EXTRACT('true','$')),
        '$.features.media_pinterest', IF(JSON_CONTAINS_PATH(config_json,'one','$.features.media_pinterest'),JSON_EXTRACT(config_json,'$.features.media_pinterest'),JSON_EXTRACT('true','$'))),
    revision=revision+1,updated_by=0,updated_at=UNIX_TIMESTAMP()
WHERE chat_id=0 AND (NOT JSON_CONTAINS_PATH(config_json,'one','$.features.media_twitter') OR NOT JSON_CONTAINS_PATH(config_json,'one','$.features.media_pinterest'));

COMMIT;
