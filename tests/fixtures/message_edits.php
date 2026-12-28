<?php
declare(strict_types=1);

function createMessageEditsFixture(PDO $db,string $prefix): void
{
    $db->exec("CREATE TEMPORARY TABLE {$prefix}bot_message_edits (
        id INTEGER PRIMARY KEY, bot_name VARCHAR(100), chat_id BIGINT, message_id BIGINT,
        user_id BIGINT, original_message TEXT, edited_message TEXT, edit_date DATETIME
    )");
}
