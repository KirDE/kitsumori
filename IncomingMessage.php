<?php

namespace kirde\KobametalBot;

// Eingehende Nachricht
class IncomingMessage {
    public $dataString;
    public $data = [];
    public $type = '';
    public $botName = '';
    public $customEmojis = [];
    public $dbMessage = '';

    public function __construct($botName, $inputData = null) {
        $this->botName = $botName;
        $this->dataString = $inputData ?? file_get_contents("php://input");

        // Text
    // Historical private update omitted.
        //error_log($this->dataString);
        $this->data = json_decode($this->dataString, true);
        $this->type = $this->detectType();

        if (isset($this->data['message']['text'])) {
            $this->data['message']['text'] = str_ireplace('@'.$this->botName, '', $this->data['message']['text']);
        }
        if(!empty($this->data['message']['entities'])) {
            foreach ($this->data['message']['entities'] as $entity) {
                if(!empty($entity['custom_emoji_id'])) {
                    $this->customEmojis[] = $entity['custom_emoji_id'];
                }
            }
        }
        $this->fillDbMessage();
    }

    private function detectType(): ?string {
        if (isset($this->data['callback_query'])) {
            return 'callback_query';
        }

        if (!isset($this->data['message'])) {
            return null;
        }

        $message = $this->data['message'];

        if (isset($message['text'])) {
            if (isset($message['entities']) && is_array($message['entities'])) {
                foreach ($message['entities'] as $entity) {
                    if (
                        isset($entity['type']) &&
                        $entity['type'] === 'bot_command' &&
                        $entity['offset'] === 0
                    ) {
                        return 'bot_command';
                    }
                }
            }
            // Проверка: если только эмодзи — вернуть тип 'emoji'
            $text = trim($message['text']);
            // Регулярное выражение на исключительно эмодзи
            if ($this->isOnlyEmojis($text)) {
                return 'emoji';
            }
            return 'text';
        }

        if (isset($message['animation'])) {
            return 'animation';
        }
        if (isset($message['photo'])) {
            return 'photo';
        }
        if (isset($message['audio'])) {
            return 'audio';
        }
        if (isset($message['voice'])) {
            return 'voice';
        }
        if (isset($message['video'])) {
            return 'video';
        }
        if (isset($message['video_note'])) {
            return 'video_note';
        }
        if (isset($message['sticker'])) {
            return 'sticker';
        }
        if (isset($message['document'])) {
            return 'document';
        }
        if (isset($message['location'])) {
            return 'location';
        }
        if (isset($message['contact'])) {
            return 'contact';
        }
        if (isset($message['poll'])) {
            return 'poll';
        }
        if (isset($message['dice'])) {
            return 'dice';
        }

        return null;
    }

    private function fillDbMessage() {
        $message = $this->data['message'] ?? [];

        switch ($this->type) {
            case 'emoji':
                $this->dbMessage = $message['text'] ?? '';
                if (!empty($message['entities'])) {
                    $customEmojiIds = [];
                    foreach ($message['entities'] as $entity) {
                        if (
                            isset($entity['type'], $entity['custom_emoji_id']) &&
                            $entity['type'] === 'custom_emoji'
                        ) {
                            $customEmojiIds[] = $entity['custom_emoji_id'];
                        }
                    }
                    if (!empty($customEmojiIds)) {
                        $this->dbMessage .= '|' . implode('|', $customEmojiIds);
                    }
                }
                break;
            case 'text':
            case 'bot_command':
                $this->dbMessage = $message['text'] ?? '';
                break;

            case 'animation':
                $this->dbMessage = $message['animation']['file_id'] ?? '';
                break;

            case 'photo':
                // photo — массив, лучшего качества последний элемент
                if (!empty($message['photo']) && is_array($message['photo'])) {
                    $best = end($message['photo']);
                    $this->dbMessage = $best['file_id'] ?? '';
                } else {
                    $this->dbMessage = '';
                }
                break;

            case 'audio':
                $this->dbMessage = $message['audio']['file_id'] ?? '';
                break;

            case 'voice':
                $this->dbMessage = $message['voice']['file_id'] ?? '';
                break;

            case 'video':
                $this->dbMessage = $message['video']['file_id'] ?? '';
                break;

            case 'video_note':
                $this->dbMessage = $message['video_note']['file_id'] ?? '';
                break;

            case 'sticker':
                $this->dbMessage = $message['sticker']['file_id'] ?? '';
                break;

            case 'document':
                $this->dbMessage = $message['document']['file_id'] ?? '';
                break;

            case 'location':
                $this->dbMessage = isset($message['location']) ? json_encode($message['location']) : '';
                break;

            case 'contact':
                $this->dbMessage = isset($message['contact']) ? json_encode($message['contact']) : '';
                break;

            case 'poll':
                $this->dbMessage = $message['poll']['id'] ?? '';
                break;

            case 'dice':
                $this->dbMessage = $message['dice']['emoji'] ?? '';
                break;

            default:
                $this->dbMessage = '';
        }
    }

    /**
     * Проверяет, содержит ли строка ТОЛЬКО эмодзи (можно несколько подряд, пробелы игнорируются)
     */
    private function isOnlyEmojis(string $text): bool {
        $text = preg_replace('/\s+/u', '', $text);
        if ($text === '') return false;
        // Unicode диапазоны эмодзи (частично, можно дополнять)
        $regex = '/^(?:[\x{1F1E6}-\x{1F1FF}]|' . // 🇦🇿 (флаги)
            '[\x{1F300}-\x{1F5FF}]|' .           // 🎃 и прочее
            '[\x{1F600}-\x{1F64F}]|' .           // 😄 и прочие смайлы
            '[\x{1F680}-\x{1F6FF}]|' .           // 🚀 и прочие транспорт
            '[\x{2600}-\x{26FF}]|' .             // ☀️ и т.п.
            '[\x{2700}-\x{27BF}]|' .             // ✂️ и т.п.
            '[\x{1F900}-\x{1F9FF}]|' .           // 🤖 и новые эмодзи
            '[\x{1FA70}-\x{1FAFF}]|' .           // 🪀 и новые объекты
            '[\x{1F650}-\x{1F67F}]' .            // старые символы
            ')+$/u';
        return preg_match($regex, $text) === 1;
    }


}