<?php

namespace kirde\KobametalBot;

// Incoming message
class IncomingMessage
{
    public $dataString;
    public $data = [];
    public $type = '';
    public $botName = '';
    public $customEmojis = [];
    public $dbMessage = '';

    public function __construct($botName = null, $inputData = null)
    {
        if ($botName === null) {
            $config = include __DIR__ . '/config.php';
            $botName = $config['botName'] ?? '';
        }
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

    private function detectType(): ?string
    {
        if (isset($this->data['callback_query'])) {
            return 'callback_query';
        }

        if (isset($this->data['edited_message'])) {
            $this->data['message'] = $this->data['edited_message'];
            return 'edited_message';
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
            // Check: if only emojis, return type 'emoji'
            $text = trim($message['text']);
            // Regular expression for emojis only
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
        if (isset($message['new_chat_members'])) {
            return 'new_chat_members';
        }
        if (isset($message['left_chat_member'])) {
            return 'left_chat_member';
        }

        return null;
    }

    private function fillDbMessage()
    {
        $message = $this->data['message'] ?? [];

        // For edited messages, resolve the actual content type
        // so the switch below can fill dbMessage correctly
        $type = $this->type;
        if ($type === 'edited_message') {
            if (isset($message['text']))           $type = 'text';
            elseif (isset($message['photo']))      $type = 'photo';
            elseif (isset($message['animation']))  $type = 'animation';
            elseif (isset($message['video']))      $type = 'video';
            elseif (isset($message['audio']))      $type = 'audio';
            elseif (isset($message['voice']))      $type = 'voice';
            elseif (isset($message['video_note'])) $type = 'video_note';
            elseif (isset($message['sticker']))    $type = 'sticker';
            elseif (isset($message['document']))   $type = 'document';
            elseif (isset($message['location']))   $type = 'location';
            elseif (isset($message['contact']))    $type = 'contact';
            elseif (isset($message['poll']))       $type = 'poll';
            elseif (isset($message['dice']))       $type = 'dice';
        }

        switch ($type) {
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
                // photo is an array, the last element is the best quality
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

            case 'new_chat_members':
                $this->dbMessage = json_encode($message['new_chat_members']);
                break;

            case 'left_chat_member':
                $this->dbMessage = json_encode($message['left_chat_member']);
                break;

            default:
                $this->dbMessage = '';
        }
    }

    /**
     * Checks if the string contains ONLY emojis (multiple allowed, spaces ignored)
     */
    private function isOnlyEmojis(string $text): bool
    {
        $text = preg_replace('/\s+/u', '', $text);
        if ($text === '') {
            return false;
        }
        // Unicode emoji ranges (partial, can be extended)
        $regex = '/^(?:[\x{1F1E6}-\x{1F1FF}]|' . // flags
            '[\x{1F300}-\x{1F5FF}]|' .           // symbols & animals
            '[\x{1F600}-\x{1F64F}]|' .           // emoticons
            '[\x{1F680}-\x{1F6FF}]|' .           // transport & map
            '[\x{2600}-\x{26FF}]|' .             // miscellaneous symbols
            '[\x{2700}-\x{27BF}]|' .             // dingbats
            '[\x{1F900}-\x{1F9FF}]|' .           // additional emoticons
            '[\x{1FA70}-\x{1FAFF}]|' .           // objects
            '[\x{1F650}-\x{1F67F}]' .            // ornamental dingbats
            ')+$/u';
        return preg_match($regex, $text) === 1;
    }


}