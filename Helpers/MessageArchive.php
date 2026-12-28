<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Project the latest saved body without changing the original used for combo matching. */
final class MessageArchive
{
    public const BODY = "CASE WHEN e.id IS NULL THEN m.message ELSE COALESCE(e.edited_message, '') END";

    /** Medoo resolves the configured prefix on both sides of the lookup. */
    public static function bodyColumn(string $bot): \Medoo\Raw
    {
        return \Medoo\Medoo::raw("COALESCE((
            SELECT COALESCE(latest.edited_message, '') FROM <bot_message_edits> latest
            WHERE latest.bot_name=:edit_bot AND latest.chat_id=<bot_messages.chat_id>
              AND latest.message_id=<bot_messages.message_id>
            ORDER BY latest.edit_date DESC, latest.id DESC LIMIT 1
        ), <bot_messages.message>)", [':edit_bot'=>$bot]);
    }

    public static function select(string $prefix, bool $named=false, bool $ingestion=false): string
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) {
            throw new \InvalidArgumentException('Invalid archive prefix');
        }
        $edits = '`' . $prefix . 'bot_message_edits`';
        // Legacy archive and edit tables can use different collations. Bind the
        // same tenant in both scopes instead of comparing their string columns.
        $bot = $named ? ':edit_bot' : '?';
        // Telegram edit times are second-resolution. Break ties with the row ID.
        $columns = $ingestion ? 'm.id AS ingestion_id, ' : '';
        return "SELECT {$columns}m.message_id, m.user_id, m.type, m.date, m.reply_to_message_id,
                       e.id AS edit_id, " . self::BODY . " AS message
                FROM `{$prefix}bot_messages` m
                LEFT JOIN $edits e ON e.id = (
                    SELECT latest.id FROM $edits latest
                    WHERE latest.bot_name=$bot AND latest.chat_id=m.chat_id
                      AND latest.message_id=m.message_id
                    ORDER BY latest.edit_date DESC, latest.id DESC LIMIT 1
                )";
    }
}
