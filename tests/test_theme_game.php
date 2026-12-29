<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatActions, Hanabie, IncomingMessage, Stats};
use kirde\KobametalBot\Modules\{AiModule, GameModule, ImageEditModule, ImageModule, MemeModule, Module, PsychoModule, SongModule};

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
            new GameModule($this), new ImageModule($this), new ImageEditModule($this),
            new MemeModule($this), new PsychoModule($this), new SongModule($this),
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
    'songs' => ['Title B'],
    'prompts' => ['image_default' => ['  ', 'Fixture sunrise'], 'image_edit_default' => 'Fixture sunset',
        'meme_default' => ['Fixture joke'], 'psycho' => 'Fixture listener', 'game' => 'Fixture clue'],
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

foreach ([-11, -22] as $chat) {
    $bot->input($chat, ['text' => '/song']);
    checkTheme(end($bot->sent)[1] === ($chat === -22 ? 'Title B' : 'common.music_unavailable'), 'Song catalogue isolation');
    $bot->input($chat, ['text' => '/i']);
    $bot->input($chat, ['text' => '/ie', 'reply_to_message' => $photo]);
    $bot->input($chat, ['text' => '/meme']);
    $bot->input($chat, ['text' => $chat === -22 ? '/psycho' : '/psycho Title A']);
}
checkTheme(array_slice(array_column($bot->ai->queries, 0), 4) === ['Fixture sunrise', 'Fixture sunset', 'Fixture joke', 'Title B'], 'Optional profile prompts and songs');
checkTheme(str_contains(end($bot->ai->queries)[1], 'Fixture listener'), 'Psycho instructions selected by chat');
checkTheme(!str_contains(json_encode(array_slice($bot->ai->queries, 0, 4)), 'Fixture'), 'No theme leaking into another chat');
checkTheme(stripos(json_encode([$bot->ai->queries, $bot->ai->photos]), 'babymetal') === false, 'Neutral defaults');
checkTheme(Stats::detectSpecialWords('Topic') === [] && Stats::detectSpecialWords('Topic', ['topic']) === ['word_babymetal'], 'Optional statistics keyword');
try {
    new Hanabie($bot);
    throw new RuntimeException('Shop must require a profile');
} catch (InvalidArgumentException) {}
$bot->profiles[-22]['shop'] = ['group_code' => 'G008'];
final class ThemeShop extends Hanabie
{
    public array $catalogue = ['A'];
    public function log($text) {}
    protected function fetchWebpage(string $url): string|false
    {
        checkTheme(str_ends_with($url, '?cd=G008'), 'Shop page must use the profile group');
        if (!$this->catalogue) { return '<html>Maintenance</html>'; }
        return implode('', array_map(static fn($id) =>
            '<li class="custom__spec"><a class="title text__link" href="https://example.test/?cd=' . $id . '">'
            . 'Product ' . $id . '</a></li>', $this->catalogue));
    }
}
$shop = new ThemeShop($bot);
checkTheme($shop->checkForNewProducts() === [], 'Shop must prime without posting old products');
$shop->catalogue[] = 'B';
checkTheme(array_keys($shop->checkForNewProducts()) === ['B'], 'Only a new product should appear');
checkTheme(str_contains($shop->getNotificationMessage()[0], 'Product B'), 'New product rendered');
checkTheme($shop->checkForNewProducts() === [], 'No duplicate notifications');
$snapshot = $bot->state;
$shop->catalogue = [];
try {
    $shop->checkForNewProducts();
    throw new LogicException('A maintenance page must fail the shop job');
} catch (RuntimeException) {}
checkTheme($bot->state === $snapshot, 'Maintenance must preserve the previous catalogue');
$other = new ThemeBot();
$other->botName = '@other_fixture';
$other->chatId = -22;
$other->profiles[-22]['shop'] = $bot->profiles[-22]['shop'];
$other->state['hanabie_products_G008'] = '[]';
$first = new ThemeShop($other);
$first->catalogue = ['A', 'B'];
checkTheme($first->checkForNewProducts() === [], 'An empty legacy snapshot must prime silently');
foreach ([$bot, $other] as $owner) {
    $next = new ThemeShop($owner);
    $next->catalogue = ['A', 'B', 'C'];
    checkTheme(array_keys($next->checkForNewProducts()) === ['C'], 'Each bot should announce only the new item');
}
if (extension_loaded('gd')) {
    $template = (new ReflectionMethod(MemeModule::class, 'neutralTemplate'))->invoke(null);
    checkTheme(imagesx($template) === 1684 && imagesy($template) === 1660, 'Neutral template must fit all caption regions');
}

echo "Theme and game checks passed.\n";
