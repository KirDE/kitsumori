<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

final class ImageFileModule extends Module
{
    public function getName(): string
    {
        return 'image_file';
    }

    public function getCommands(): array
    {
        return ['/if'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.imagefile');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $reply = $message->data['message']['reply_to_message'] ?? null;
        if (!is_array($reply) || empty($reply['message_id'])) {
            $this->bot->sendMessage($this->bot->t('images.file_reply'), ['reply' => true]);
            return;
        }

        $original = $this->bot->findOriginalImage((int)$reply['message_id']);
        if ($original === null) {
            $this->bot->sendMessage($this->bot->t('images.original_missing'), ['reply' => true]);
            return;
        }

        $response = $this->bot->sendDocument($original['path'], [
            'reply_to_message_id' => (int)$reply['message_id'],
            'filename' => $original['original_name'],
            'mime_type' => $original['mime_type'],
        ]);
        if (empty($response['ok'])) {
            $this->bot->sendMessage($this->bot->t('images.send_failed'), ['reply' => true]);
        }
    }
}
