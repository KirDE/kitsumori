<?php

namespace kirde\KobametalBot\Modules;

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
        $source = '';
        if (!empty($reply['text'])) {
            $source = $reply['text'];
        } elseif (!empty($reply['caption'])) {
            $source = $reply['caption'];
        }
        if (empty($source)) {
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

        $translation = $this->bot->getModule('ai')->query($source, $fixed);

        $originalMessageId = $reply['message_id'];
        $this->bot->sendMessage($translation, ['reply_to_message_id' => $originalMessageId, 'parse_mode' => 'markdown']);

        // Delete the command message (/t ...)
        try {
            $this->bot->deleteMessage($this->bot->chatId, $this->bot->messageId);
        } catch (\Throwable $e) {
            $this->bot->log('Delete message failed: ' . $e->getMessage());
        }
    }
}
