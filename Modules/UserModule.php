<?php

namespace kirde\KobametalBot\Modules;
require_once dirname(__DIR__).'/Helpers/AiResult.php';
use kirde\KobametalBot\Helpers\AiResult;

use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\Helpers\MessageArchive;
use kirde\KobametalBot\IncomingMessage;

class UserModule extends Module
{

    public function getName(): string
    {
        return 'user';
    }

    public function getCommands(): array
    {
        return ['/user', '/u'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.user');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        // Admin restriction check
        if (!in_array($this->bot->userId, $this->bot->adminIds)) {
            return;
        }

        $paramStr = trim(implode(' ', $params));
        $user = $this->bot->db->get("bot_users", "*", [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "user_username" => str_replace('@', '', $paramStr)
            ]
        ]);

        if ($user) {
            // This admin-only report spans all chats stored by this bot. Do not
            // cap the oldest records: that can hide every newer chat entirely.
            $messages = $this->bot->db->select("bot_messages", ['message'=>MessageArchive::bodyColumn($this->bot->botName), "type"], [
                "AND" => [
                    "bot_name"   => $this->bot->botName,
                    "user_id"    => $user['user_id']
                ],
                "ORDER" => ["date" => "ASC", "chat_id" => "ASC", "message_id" => "ASC"]
            ]);

            if ($messages) {
                $formattedMessages = [];
                foreach ($messages as $msg) {
                    // Imported legacy text has no type. Never pass media file
                    // IDs or service-event payloads to the profile analysis.
                    if (!in_array($msg['type'] ?? null, [null, '', 'text', 'rich_message'], true)) {
                        continue;
                    }
                    $messageText = StringsHelper::getPlainMessageText(
                        (string)($msg['message'] ?? ''),
                        $msg['type'] ?? null
                    );
                    if (trim($messageText) === '') {
                        continue;
                    }
                    $formattedMessages[] = $messageText;
                }
                if (!$formattedMessages) {
                    $this->bot->sendMessage($this->bot->t('common.user_messages_missing'), ['reply' => true]);
                    return;
                }
                 $fixed = 'Это все сообщения от одного пользователя. Проанализируй их и составь наиболее подробное его описание. Личные данные (имя, возраст, расположение), увлечения, желания итд.
                    Если информация не доступна напрямую, то предположи исходя из косвенных признаков.
                    Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, заголовки #, списки, таблицы, цитаты, спойлеры ||spoiler||, ссылки [text](url), код).
                    ';
                $summary = AiResult::attempt(fn() => $this->bot->getModule('ai')->query(implode("\n", $formattedMessages), $fixed));
                if ($summary === null) {
                    $this->bot->sendMessage($this->bot->t('common.model_failed'), ['reply' => true]);
                    return;
                }
                $this->bot->sendMessage($summary, ['reply' => true, 'parse_mode' => 'markdown']);
            } else {
                $this->bot->sendMessage($this->bot->t('common.user_messages_missing'), ['reply' => true]);
            }
        } else {
            $this->bot->sendMessage($this->bot->t('common.user_missing'), ['reply' => true]);
        }
    }
}
