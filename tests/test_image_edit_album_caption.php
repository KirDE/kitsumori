<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Modules {
    // Virtual clock to exercise the real polling loop without wall-clock sleeps.
    function hrtime(bool $asNumber): int { return $GLOBALS['albumTestTime']; }
    function usleep(int $microseconds): void { $GLOBALS['albumTestTime'] += $microseconds * 1000; }
}

namespace {
    foreach (['Helpers/StringsHelper', 'Helpers/ImageError', 'Helpers/ImageOrder', 'Helpers/ChatAiPolicy', 'ChatActions', 'Bot', 'IncomingMessage',
        'Modules/Module', 'Modules/AiModule', 'Modules/ImageEditModule'] as $file) {
        require_once __DIR__ . '/../' . $file . '.php';
    }

    use kirde\KobametalBot\Bot;
    use kirde\KobametalBot\ChatActions;
    use kirde\KobametalBot\IncomingMessage;
    use kirde\KobametalBot\Modules\AiModule;
    use kirde\KobametalBot\Modules\ImageEditModule;
    use kirde\KobametalBot\Modules\Module;

    final class AlbumStore {
        public array $rows = [];

        public function select(string $table, array $columns, array $where): array
        {
            same('bot_messages', $table, 'queries the existing message store');
            same(['bot_name', 'chat_id', 'media_group_id', 'type'], array_keys($where['AND']), 'scopes every album lookup');
            same(['message_id' => 'ASC'], $where['ORDER'], 'Telegram order');
            $rows = array_filter($this->rows, static function ($row) use ($where) {
                if ($row['arrive_at'] > $GLOBALS['albumTestTime']) {
                    return false;
                }
                foreach ($where['AND'] as $field => $value) {
                    if (!in_array($row[$field], (array)$value, true)) {
                        return false;
                    }
                }
                return true;
            });
            usort($rows, static fn($a, $b) => $a['message_id'] <=> $b['message_id']);
            return $rows;
        }
    }

    final class CaptureImageAi extends AiModule {
        public array $requests = [];
        public array $edits = [];
        public function __construct() {}
        public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
        {
            $this->requests[] = $prompt;
            return $prompt;
        }
        public function imageEdit($images, $prompt = '', ?string $forcedProvider = null)
        {
            $this->edits[] = [$images, $prompt, $forcedProvider];
            // Stops without external calls, image writes, uploads, or wallet changes.
            return ['error_code' => 'content_policy'];
        }
    }

    final class AlbumBot extends Bot {
        public array $downloads = [];
        public array $notices = [];
        public ?string $missingFileId = null;
        public CaptureImageAi $ai;

        public function __construct()
        {
            $this->botName = '@album_test';
            $this->chatId = -10001;
            $this->userId = 42;
            $this->db = new AlbumStore();
            $this->chatActions = new ChatActions($this);
            $this->ai = new CaptureImageAi();
            (new ReflectionProperty(Bot::class, 'modules'))->setValue($this, [new ImageEditModule($this)]);
        }
        public function themeProfile(int|string|null $chatId = null): array { return ["legacy_reactions" => false, "activation_required" => false]; }
        public function chatAiPolicy(int|string|null $chatId = null): array {
            return ['images' => true, 'model' => \kirde\KobametalBot\Helpers\ChatAiPolicy::ASTRA];
        }
        public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return false; }
        public function getSettings($userId) { return ['image_edit' => 1]; }
        public function checkPermissions($function, $userId = null) { return false; }
        public function log($text) {}
        public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
        public function getModule(string $name): ?Module { return $name === 'ai' ? $this->ai : null; }
        public function downloadImage($photoId, int $maxBytes = self::DOWNLOAD_MAX_BYTES)
        {
            $this->downloads[] = $photoId;
            return $photoId === $this->missingFileId ? false : 'bytes:' . $photoId;
        }
        public function sendMessage($text, $param = []) { $this->notices[] = $text; }
    }

    function same(mixed $expected, mixed $actual, string $label): void
    {
        if ($expected !== $actual) {
            fwrite(STDERR, 'FAIL: ' . $label . ' — ' . var_export($actual, true) . "\n");
            exit(1);
        }
    }

    function photo(string $fileId): array
    {
        return ['photo' => [['file_id' => 'thumbnail'], ['file_id' => $fileId]]];
    }

    function incoming(array $fields, string $kind = 'message'): IncomingMessage
    {
        return new IncomingMessage('album_test', json_encode([$kind => $fields + [
            'from' => ['id' => 42], 'chat' => ['id' => -10001], 'message_id' => 10,
        ]], JSON_THROW_ON_ERROR));
    }

    function item(int $id, array $media, int $arriveAt = 0, array $scope = []): array
    {
        $message = incoming($media);
        return $scope + ['bot_name' => '@album_test', 'chat_id' => -10001, 'media_group_id' => 'group',
            'type' => $message->type, 'message_id' => $id, 'message' => $message->dbMessage, 'arrive_at' => $arriveAt];
    }

    function runAlbumCommand(AlbumBot $bot, IncomingMessage $update): void
    {
        $GLOBALS['albumTestTime'] = 0;
        $bot->incomingMessage = $update;
        $bot->work();
    }

    $caption = photo('outfit') + ['message_id' => 102, 'media_group_id' => 'group',
        'caption' => '/iec@album_test Use outfit from the second picture, including pink shoes.'];
    $album = [
        item(102, $caption),
        item(101, photo('person'), 750_000_000),
        item(103, ['document' => ['mime_type' => 'image/png', 'file_id' => 'detail']], 1_750_000_000),
        item(104, ['document' => ['mime_type' => 'application/pdf', 'file_id' => 'skip']]),
        item(70, photo('other-group'), 0, ['media_group_id' => 'other']),
        item(71, photo('other-chat'), 0, ['chat_id' => -10002]),
        item(72, photo('other-bot'), 0, ['bot_name' => '@different']),
    ];

    $bot = new AlbumBot();
    $bot->db->rows = $album;
    // A reply attached to the album must not override its own images.
    $update = incoming($caption + ['reply_to_message' => photo('not-in-album')]);
    same('photo', $update->type, 'caption stays a photo in history');
    runAlbumCommand($bot, $update);
    same(['person', 'outfit', 'detail'], $bot->downloads, 'late earlier item stays first and late reference is included');
    same(['Use outfit from the second picture, including pink shoes.'], $bot->ai->requests, 'caption arguments reach prompt builder');
    same(1, count($bot->ai->edits), 'caption executes once without provider fallback');
    same(['bytes:person', 'bytes:outfit', 'bytes:detail'], $bot->ai->edits[0][0], 'provider receives images in album order');
    same(AiModule::CHATGPT, $bot->ai->edits[0][2], '/iec in caption selects OpenAI');
    same(true, str_starts_with($bot->ai->edits[0][1], 'Use the first supplied image as the primary image'), 'prompt marks the first image as primary');

    $bot = new AlbumBot();
    $bot->db->rows = $album;
    $bot->missingFileId = 'outfit';
    runAlbumCommand($bot, incoming($caption));
    same(['images.fetch_failed'], $bot->notices, 'no renumbering when a referenced middle image cannot be downloaded');
    same([], $bot->ai->edits, 'no edit with a missing middle image');

    $bot = new AlbumBot();
    $bot->db->rows = [$album[0]];
    runAlbumCommand($bot, incoming($caption));
    same(['images.album_unavailable'], $bot->notices, 'album with no sibling times out');
    same([], $bot->downloads, 'incomplete album is not sent to the editor');

    $bot = new AlbumBot();
    $bot->db->rows = [item(101, photo('person')), $album[0]];
    runAlbumCommand($bot, incoming(['text' => '/iec edit this', 'reply_to_message' => $caption]));
    same(['outfit', 'person'], $bot->downloads, 'reply still puts the selected item first');

    $bot = new AlbumBot();
    runAlbumCommand($bot, incoming($caption + ['reply_to_message' => photo('not-in-album')], 'edited_message'));
    same([], $bot->downloads, 'editing an album caption does not rerun the command');

    $bot = new AlbumBot();
    $caption['caption'] = '/iec@different ignore this';
    runAlbumCommand($bot, incoming($caption));
    same([], $bot->downloads, 'caption addressed to a different bot is ignored');

    echo "Image edit album-caption regressions passed.\n";
}
