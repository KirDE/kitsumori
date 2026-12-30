<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';
require_once __DIR__.'/Helpers/TelegramUpdate.php';

// Incoming message
class IncomingMessage
{
    public $dataString;
    public $data = [];
    public $type = '';
    public $botName = '';
    public $customEmojis = [];
    public $dbMessage = '';
    private Helpers\TelegramUpdate $update;

    public function envelope(): Helpers\TelegramUpdate
    {
        return $this->update;
    }

    public function __construct($botName = null, $inputData = null)
    {
        if ($botName === null) {
            $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
            $botName = $config['botUsername'] ?? $config['botName'] ?? '';
        }
        $this->botName = $botName;
        $this->dataString = $inputData ?? file_get_contents("php://input");

        // Text
        //error_log($this->dataString);
        $this->data = json_decode($this->dataString, true);
        $this->update = Helpers\TelegramUpdate::parse(is_array($this->data) ? $this->data : []);
        if (!$this->update->supported()) {
            $this->type = null;
            return;
        }

        // Pre-flatten rich messages to text so that rules, command parsing,
        // reply-based commands, and passive modules run seamlessly.
        if (isset($this->data['message']) && is_array($this->data['message'])) {
            $this->normalizeRichMessageText($this->data['message']);
        }
        if (isset($this->data['edited_message']) && is_array($this->data['edited_message'])) {
            $this->normalizeRichMessageText($this->data['edited_message']);
        }
        if (isset($this->data['callback_query']['message']) && is_array($this->data['callback_query']['message'])) {
            $this->normalizeRichMessageText($this->data['callback_query']['message']);
        }

        $this->type = $this->detectType();

        // Preserve exact mentions: routing and prompt intent depend on them.
        // CommandRouter normalizes only the leading /command@target.
        if(!empty($this->data['message']['entities'])) {
            foreach ($this->data['message']['entities'] as $entity) {
                if(!empty($entity['custom_emoji_id'])) {
                    $this->customEmojis[] = $entity['custom_emoji_id'];
                }
            }
        }
        $this->fillDbMessage();
    }

    private function normalizeRichMessageText(array &$message): void
    {
        if (isset($message['rich_message']) && is_array($message['rich_message'])) {
            $message['text'] = Helpers\StringsHelper::flattenRichMessage($message['rich_message']);
        }

        if (isset($message['reply_to_message']) && is_array($message['reply_to_message'])) {
            $this->normalizeRichMessageText($message['reply_to_message']);
        }
    }

    private function detectType(): ?string
    {
        if (isset($this->data['message_reaction'])) {
            return 'message_reaction';
        }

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

        if (isset($message['rich_message'])) {
            return 'rich_message';
        }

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
        if (isset($message['pinned_message'])) {
            return 'pinned_message';
        }
        if (isset($message['new_chat_title'])) {
            return 'new_chat_title';
        }
        if (isset($message['new_chat_photo'])) {
            return 'new_chat_photo';
        }
        if (isset($message['delete_chat_photo'])) {
            return 'delete_chat_photo';
        }
        if (isset($message['group_chat_created']) || isset($message['supergroup_chat_created']) || isset($message['channel_chat_created'])) {
            return 'chat_created';
        }
        if (isset($message['migrate_to_chat_id']) || isset($message['migrate_from_chat_id'])) {
            return 'chat_migrated';
        }
        if (isset($message['forum_topic_created'])) {
            return 'forum_topic_created';
        }
        if (isset($message['forum_topic_edited'])) {
            return 'forum_topic_edited';
        }
        if (isset($message['forum_topic_closed']) || isset($message['forum_topic_reopened'])) {
            return 'forum_topic_action';
        }
        if (isset($message['general_forum_topic_hidden']) || isset($message['general_forum_topic_unhidden'])) {
            return 'forum_topic_action';
        }
        if (isset($message['video_chat_started'])) {
            return 'video_chat_started';
        }
        if (isset($message['video_chat_ended'])) {
            return 'video_chat_ended';
        }
        if (isset($message['video_chat_participants_invited'])) {
            return 'video_chat_participants_invited';
        }
        if (isset($message['game'])) {
            return 'game';
        }
        if (isset($message['venue'])) {
            return 'venue';
        }
        if (isset($message['invoice'])) {
            return 'invoice';
        }
        if (isset($message['successful_payment'])) {
            return 'successful_payment';
        }
        if (isset($message['web_app_data'])) {
            return 'web_app_data';
        }
        if (isset($message['proximity_alert_triggered'])) {
            return 'proximity_alert';
        }
        if (isset($message['write_access_allowed'])) {
            return 'write_access_allowed';
        }
        if (isset($message['boost_added'])) {
            return 'boost_added';
        }
        if (isset($message['community_chat_joined'])) {
            return 'community_chat_joined';
        }
        if (isset($message['chat_background_set'])) {
            return 'chat_background_set';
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
            if (isset($message['rich_message']))   $type = 'rich_message';
            elseif (isset($message['text']))       $type = 'text';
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
            case 'rich_message':
                $this->dbMessage = isset($message['rich_message']) ? json_encode($message['rich_message'], JSON_UNESCAPED_UNICODE) : '';
                break;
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
                $this->dbMessage = \kirde\KobametalBot\Helpers\StringsHelper::extractTextWithLinks($message);
                break;

            case 'animation':
                $fileId = $message['animation']['file_id'] ?? '';
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
                break;

            case 'photo':
                // photo is an array, the last element is the best quality
                if (!empty($message['photo']) && is_array($message['photo'])) {
                    $best = end($message['photo']);
                    $fileId = $best['file_id'] ?? '';
                } else {
                    $fileId = '';
                }
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
                break;

            case 'audio':
                $fileId = $message['audio']['file_id'] ?? '';
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
                break;

            case 'voice':
                $fileId = $message['voice']['file_id'] ?? '';
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
                break;

            case 'video':
                $fileId = $message['video']['file_id'] ?? '';
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
                break;

            case 'video_note':
                $fileId = $message['video_note']['file_id'] ?? '';
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
                break;

            case 'sticker':
                $fileId = $message['sticker']['file_id'] ?? '';
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
                break;

            case 'document':
                $fileId = $message['document']['file_id'] ?? '';
                $this->dbMessage = Helpers\StringsHelper::buildStoredMediaMessage((string)$fileId, $message);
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

            case 'pinned_message':
                // Store the text or type of the pinned message
                $pinned = $message['pinned_message'] ?? [];
                $this->dbMessage = $pinned['text'] ?? $pinned['caption'] ?? '[media]';
                break;

            case 'new_chat_title':
                $this->dbMessage = $message['new_chat_title'] ?? '';
                break;

            case 'new_chat_photo':
                if (!empty($message['new_chat_photo']) && is_array($message['new_chat_photo'])) {
                    $best = end($message['new_chat_photo']);
                    $this->dbMessage = $best['file_id'] ?? '';
                } else {
                    $this->dbMessage = '';
                }
                break;

            case 'delete_chat_photo':
                $this->dbMessage = 'deleted';
                break;

            case 'chat_created':
                $this->dbMessage = 'created';
                break;

            case 'chat_migrated':
                $this->dbMessage = $message['migrate_to_chat_id'] ?? $message['migrate_from_chat_id'] ?? '';
                break;

            case 'forum_topic_created':
                $this->dbMessage = $message['forum_topic_created']['name'] ?? '';
                break;

            case 'forum_topic_edited':
                $this->dbMessage = $message['forum_topic_edited']['name'] ?? '';
                break;

            case 'forum_topic_action':
                $this->dbMessage = 'action';
                break;

            case 'video_chat_started':
                $this->dbMessage = 'started';
                break;

            case 'video_chat_ended':
                $duration = $message['video_chat_ended']['duration'] ?? 0;
                $this->dbMessage = (string)$duration;
                break;

            case 'video_chat_participants_invited':
                $this->dbMessage = json_encode($message['video_chat_participants_invited']['users'] ?? []);
                break;

            case 'game':
                $this->dbMessage = $message['game']['title'] ?? '';
                break;

            case 'venue':
                $this->dbMessage = json_encode($message['venue'] ?? []);
                break;

            case 'invoice':
                $this->dbMessage = $message['invoice']['title'] ?? '';
                break;

            case 'successful_payment':
                $this->dbMessage = json_encode($message['successful_payment'] ?? []);
                break;

            case 'web_app_data':
                $this->dbMessage = $message['web_app_data']['data'] ?? '';
                break;

            case 'proximity_alert':
                $this->dbMessage = json_encode($message['proximity_alert_triggered'] ?? []);
                break;

            case 'write_access_allowed':
                $this->dbMessage = 'allowed';
                break;

            case 'boost_added':
                $this->dbMessage = (string)($message['boost_added']['boost_count'] ?? 1);
                break;

            case 'community_chat_joined':
                $this->dbMessage = json_encode(
                    $message['community_chat_joined'],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
                break;

            case 'chat_background_set':
                $this->dbMessage = 'set';
                break;

            default:
                $this->dbMessage = '';
        }
    }

    /**
     * Telegram can emit an edited_message together with a reaction update even
     * though the stored message content did not change. Such synthetic edits
     * must not re-run commands or passive content handlers.
     */
    public function hasSameStoredContent($storedContent): bool
    {
        if ($storedContent === null || $storedContent === false) {
            return false;
        }

        return hash_equals((string)$storedContent, $this->dbMessage);
    }

    /** Compare an edit with the newest stored version, not always the original. */
    public function isUnchangedEdit($original, $latestEdit): bool
    {
        return $this->hasSameStoredContent($latestEdit !== null && $latestEdit !== false ? $latestEdit : $original);
    }

    public function containsBotCommand(): bool
    {
        $message = $this->data['message'] ?? [];
        foreach (['entities', 'caption_entities'] as $entityField) {
            foreach (($message[$entityField] ?? []) as $entity) {
                if (($entity['type'] ?? null) === 'bot_command' && (int)($entity['offset'] ?? -1) === 0) {
                    return true;
                }
            }
        }

        return false;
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
