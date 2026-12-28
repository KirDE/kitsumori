<?php

namespace kirde\KobametalBot\Modules;
require_once dirname(__DIR__).'/Helpers/AiResult.php';
use kirde\KobametalBot\Helpers\AiResult;

use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\IncomingMessage;

class TranslateModule extends Module
{

    public function getName(): string
    {
        return 'translate';
    }

    public function getCommands(): array
    {
        return ['/translate', '/t'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.translate');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->bot->aiAccessAllowed()) {
            $this->bot->sendMessage($this->bot->t('activation.activation_required'),['reply'=>true]); return;
        }
        $policy=$this->bot->chatAiPolicy();
        if($policy['active']&&!$policy['enabled']) {
            $this->bot->sendMessage($this->bot->t('common.ai_chat_disabled'),['reply'=>true]); return;
        }

        // Must be a reply to a message
        $reply = $message->data['message']['reply_to_message'] ?? null;
        if (!$reply) {
            $this->bot->sendMessage($this->bot->t('translate.reply_required'), ['reply' => true, 'nohtml' => 1]);
            return;
        }

        // Determine source text to translate
        $source = (string)($reply['text'] ?? '');
        if (trim($source) === '') {
            $source = (string)($reply['caption'] ?? '');
        }
        if (trim($source) === '' && ($reply['media_group_id'] ?? '') !== '') {
            $source = $this->bot->sentAlbumCaption((string)$reply['media_group_id'], (int)$reply['message_id']);
            if ($source === '') {
                $source = $this->firstAlbumPhotoCaption($reply);
            }
        }
        if (trim($source) === '') {
            $this->bot->sendMessage($this->bot->t('translate.empty'), ['reply' => true, 'nohtml' => 1]);
            return;
        }

        // Explicit translation targets override the chat language.
        $targetLang = \kirde\KobametalBot\Helpers\Localization::LANGUAGE_NAMES[$this->bot->chatLocale()];
        if (!empty($params)) {
             // params is array
            $targetLang = trim(implode(' ', $params));
        }

        $fixed = 'You are a professional translator. Translate the user-provided text into ' . $targetLang . ".\n"
            . "Keep the original tone and meaning, be concise and natural.\n"
            . "If the text already appears to be in " . $targetLang . ", still rewrite it more naturally in " . $targetLang . ".\n"
            . "Return only the translated text without any explanations, prefaces, or quotes.\n"
            . "Add a title in the beginning: \"*Translated from <language> to <language>*\n\" (in italic markdown style). Replace <language> with the language you translated from and to.\n"
            . 'Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, заголовки #, списки, таблицы, цитаты, спойлеры ||spoiler||, ссылки [text](url), код).';

        $translation = AiResult::attempt(fn() => $this->bot->getModule('ai')->query($source, $fixed));
        if ($translation === null) {
            $this->bot->sendMessage($this->bot->t('common.model_failed'), ['reply' => true]);
            return;
        }

        $originalMessageId = $reply['message_id'];
        $sent = $this->bot->sendMessage($translation, ['reply_to_message_id' => $originalMessageId, 'parse_mode' => 'markdown']);
        if (empty($sent['ok'])) { return; }

        // Delete the command message (/t ...)
        try {
            $this->bot->deleteMessage($this->bot->chatId, $this->bot->messageId);
        } catch (\Throwable $e) {
            $this->bot->log('Delete message failed: ' . $e->getMessage());
        }
    }

    private function firstAlbumPhotoCaption(array $reply): string
    {
        // Telegram delivers each album item separately. The reply payload
        // contains only the tapped item, so find the first photo in history.
        $scope = ['bot_name' => $this->bot->botName, 'chat_id' => $this->bot->chatId];
        $first = $this->bot->db->get('bot_messages', ['message_id', 'message'], [
            'AND' => $scope + [
                'media_group_id' => (string)$reply['media_group_id'],
                'type' => 'photo',
            ],
            'ORDER' => ['message_id' => 'ASC'],
        ]);
        if (!$first || (isset($reply['photo']) && (int)$first['message_id'] >= (int)$reply['message_id'])) {
            // Do not replace an explicitly empty first photo, or take a
            // caption from a later photo if this one wasn't archived.
            return '';
        }

        $edited = $this->bot->db->get('bot_message_edits', 'edited_message', [
            'AND' => $scope + ['message_id' => $first['message_id']],
            'ORDER' => ['id' => 'DESC'],
        ]);
        return StringsHelper::extractStoredMediaCaption((string)($edited ?? $first['message'])) ?? '';
    }
}
