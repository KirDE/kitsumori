<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatActions, IncomingMessage};
use kirde\KobametalBot\Modules\{AiModule, GameModule, Module};

require_once dirname(__DIR__) . '/vendor/autoload.php';

function checkTheme(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

final class ThemeAI extends AiModule
{
    public array $queries = [];
    public array $photos = [];
    public string $answer = 'ENGINE_GAME_MATCH';
    public function __construct() {}
    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
    {
        $this->queries[] = [$prompt, $fixedPrompt];
        return 'Fixture response'; // Also halts meme generation before rendering.
    }
    public function imageCreate($prompt = '', ?string $forcedProvider = null) { return ['error_code' => 'content_policy']; }
    public function imageEdit($images, $prompt = '', ?string $forcedProvider = null) { return ['error_code' => 'content_policy']; }
    public function uploadImage($image, $prompt = '', $fixedPrompt = '', ?string $forcedProvider = null)
    {
        $this->photos[] = [$image, $fixedPrompt];
        return $this->answer;
    }
}

final class ThemeBot extends Bot
{
    public array $state = ['game' => 'running', 'game_secret' => 'unscoped'];
    public array $sent = [];
    public array $downloads = [];
    public array $profiles = [];
    public bool $admin = false;
    public bool $activated = true;
    public bool $analysis = true;
    public ThemeAI $ai;

    public function __construct()
    {
        $this->botName = '@theme_fixture';
        $this->userId = 51;
        $this->ai = new ThemeAI();
        $this->chatActions = new ChatActions($this);
        (new ReflectionProperty(Bot::class, 'modules'))->setValue($this, [
            new GameModule($this),
        ]);
    }

    public function input(int $chat, array $fields): void
    {
        $this->chatId = $chat;
        $this->incomingMessage = new IncomingMessage('theme_fixture', json_encode(['message' => $fields + [
            'from' => ['id' => 51], 'chat' => ['id' => $chat, 'type' => $chat < 0 ? 'supergroup' : 'private'],
            'message_id' => 301,
        ]], JSON_THROW_ON_ERROR));
        $this->work();
    }

    public function themeProfile(int|string|null $chatId = null): array
    {
        return ($this->profiles[$chatId ?? $this->chatId] ?? []) + ['legacy_reactions' => false, 'modules' => ['game']];
    }
    public function chatAiPolicy(int|string|null $chatId = null): array
    {
        return ['image_analysis' => $this->analysis, 'images' => true, 'image_access_granted' => true];
    }
    public function aiAccessAllowed(): bool { return $this->activated; }
    public function checkMemberStatus($chatId, $userId, ?array &$memberUser = null)
    {
        return $this->admin && (int)$chatId === -22 && $userId === 51 ? 'administrator' : 'member';
    }
    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return false; }
    public function getModule(string $name): ?Module { return $name === 'ai' ? $this->ai : null; }
    public function getState($state) { return $this->state[$state] ?? false; }
    public function setState($state, $value) { $this->state[$state] = $value; }
    public function sendMessage($text, $param = []) { $this->sent[] = [$this->chatId, $text]; }
    public function log($text) {}
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string { return $key; }
    public function th(string $key, array $parameters = [], int|string|null $chatId = null): string
    {
        return $key . ':' . $parameters['song'];
    }
    public function downloadImage($photoId, int $maxBytes = self::DOWNLOAD_MAX_BYTES)
    {
        $this->downloads[] = $photoId;
        return 'local:' . $photoId;
    }
}

$bot = new ThemeBot();
$photo = ['photo' => [['file_id' => 'small'], ['file_id' => 'large']]];
$bot->profiles[-22] = [
    'prompts' => ['game' => 'Fixture clue'],
];
$bot->input(-11, $photo);
$bot->input(-11, ['text' => '/game_secret@theme_fixture Title A']);
$bot->input(-11, ['text' => '/game']);
$bot->input(-22, $photo);
$bot->input(-22, ['text' => '/game']);
$bot->input(-22, $photo);
$bot->input(51, ['text' => '/game_secret -22 Attack']);
checkTheme(end($bot->sent) === [51, 'game.target_denied'], 'Private overwrite by a non-admin');
$bot->admin = true;
$bot->input(51, ['text' => '/game_secret -22 Title B']);
checkTheme(end($bot->sent) === [51, 'game.secret:Title B'], 'Private secret must be confirmed privately');
$bot->input(-22, $photo + ['caption' => '/game@theme_fixture']);
$bot->input(-22, $photo);
checkTheme(!$bot->downloads, 'Legacy/global state, missing secret, a command or inactive chat caused downloads');
$bot->input(-11, $photo + ['caption' => 'a regular caption']);
checkTheme(end($bot->sent) === [-11, 'game.guessed:Title A'], 'Captioned photo must compare, not toggle');
$bot->input(-22, ['text' => '/game']);
$bot->input(-22, $photo);
checkTheme(end($bot->sent) === [-22, 'game.guessed:Title B'], 'Private secret must only affect the authorized group');
checkTheme($bot->downloads === ['large', 'large'] && $bot->ai->photos[1][0] === 'local:large', 'Highest resolution through shared download');
checkTheme(str_contains($bot->ai->photos[1][1], 'Fixture clue') && !str_contains($bot->ai->photos[0][1], 'Fixture clue'), 'Per-chat game instructions');
$bot->analysis = false;
$bot->input(-11, $photo);
$bot->analysis = true;
$bot->activated = false;
$bot->input(-22, $photo);
checkTheme(count($bot->downloads) === 2, 'AI policy and activation before downloads');
$bot->activated = true;
$bot->ai->answer = 'ENGINE_GAME_NO_MATCH';
$count = count($bot->sent);
$bot->input(-11, $photo);
checkTheme(count($bot->ai->photos) === 3 && count($bot->sent) === $count, 'No false success on negative protocol token');

echo "Game checks passed.\n";
