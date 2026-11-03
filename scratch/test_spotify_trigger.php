<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/Helpers/StringsHelper.php';
require_once dirname(__DIR__) . '/Bot.php';
require_once dirname(__DIR__) . '/IncomingMessage.php';
require_once dirname(__DIR__) . '/Modules/Module.php';
require_once dirname(__DIR__) . '/Modules/SpotifyModule.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\SpotifyModule;

final class SpotifyTriggerBot extends Bot
{
    public array $sent = [];
    public bool $mediaEnabled = false;
    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return $this->mediaEnabled; }
    public function __construct() {}
    public function sendMessage($text, $param = []) { $this->sent[] = $text; }
}
final class SpotifyTriggerModule extends SpotifyModule
{
    public array $downloads = [];
    public function spotifyDownload($text, ?IncomingMessage $incomingMessage = null)
    {
        $this->downloads[] = $text;
    }
}
$checks = 0;
function check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAILED: ' . $label); }
    $checks++;
}
function incoming(array $fields): IncomingMessage
{
    return new IncomingMessage('test', json_encode(['message' => array_merge([
        'message_id' => 1, 'date' => 1793549000,
        'chat' => ['id' => -123, 'type' => 'supergroup'],
        'from' => ['id' => 1, 'is_bot' => false],
    ], $fields)], JSON_UNESCAPED_UNICODE));
}
$bot = new SpotifyTriggerBot();
$module = new SpotifyTriggerModule($bot);
$track = 'https://open.spotify.com/track/0123456789AbCdEf';
$cases = [
    ['reported sentence', ['text' => 'Está disponible en Spotify.'], false],
    ['plain word', ['text' => 'SPOTIFY'], false],
    ['bare service name', ['text' => 'spotify.com'], false],
    ['unrelated URL', ['text' => 'https://example.com/spotify'], false],
    ['unrelated host containing name', ['text' => 'https://notspotify.com/track/123'], false],
    ['spoofed domain suffix', ['text' => 'https://open.spotify.com.example.com/track/123'], false],
    ['Spotify URL in another URL query', ['text' => 'https://example.com/?url=' . $track], false],
    ['unsupported album', ['text' => 'https://open.spotify.com/album/123'], false],
    ['unsupported playlist', ['text' => 'https://open.spotify.com/playlist/123'], false],
    ['direct track', ['text' => $track], true],
    ['track in sentence', ['text' => 'Listen: ' . $track . '?si=test'], true],
    ['localized track', ['text' => 'https://open.spotify.com/intl-es/track/123ABC'], true],
    ['legacy play host', ['text' => 'https://play.spotify.com/track/123ABC'], true],
    ['short link', ['text' => 'https://spotify.link/example'], true],
    ['app short link', ['text' => 'https://spotify.app.link/example'], true],
    ['spoti.fi short link', ['text' => 'https://spoti.fi/example'], true],
    ['caption link', ['caption' => $track, 'photo' => [['file_id' => 'test']]], true],
    ['hidden text link', ['text' => 'Listen', 'entities' => [['type' => 'text_link', 'offset' => 0, 'length' => 6, 'url' => $track]]], true],
    ['hidden caption link', ['caption' => 'Listen', 'caption_entities' => [['type' => 'text_link', 'offset' => 0, 'length' => 6, 'url' => $track]]], true],
    ['hidden unrelated link', ['text' => 'Spotify', 'entities' => [['type' => 'text_link', 'offset' => 0, 'length' => 7, 'url' => 'https://example.com']]], false],
    ['only replied message has link', ['text' => 'Spotify', 'reply_to_message' => ['text' => $track]], false],
];
foreach ($cases as [$label, $fields, $expected]) {
    $message = incoming($fields);
    check($module->shouldHandle($message) === $expected, $label . ' detection');
    // Exercise the actual handler even when dispatch would skip it.
    $bot->chatId = -123;
    $bot->mediaEnabled = false;
    $bot->sent = [];
    $module->downloads = [];
    $module->handle($message, []);
    check($bot->sent === [], $label . ' is silent when the chat disables downloads');
    check($module->downloads === [], $label . ' never downloads when the chat disables downloads');
    $bot->chatId = -1009000000004;
    $bot->mediaEnabled = true;
    $module->handle($message, []);
    check(count($module->downloads) === (int)$expected, $label . ' permitted-chat routing');
    check($bot->sent === [], $label . ' no restriction warning');
}
foreach ([-1009000000004, -1009000000003] as $chatId) {
    $bot->chatId = $chatId;
    $module->downloads = [];
    $module->handle(incoming(['text' => $track]), []);
    check(count($module->downloads) === 1, 'existing BABYMETAL chat remains allowed');
}
echo 'spotify_trigger_checks=' . $checks . " passed\n";
