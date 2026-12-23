<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\StringsHelper;

function verifyPreview(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS: $label\n";
}

final class PreviewBot extends Bot {
    public array $posts = [];
    public bool $reject = false;
    public string $locale = 'ru';
    public function themeProfile(int|string|null $chatId = null): array { return []; }
    public function chatLocale(int|string|null $chatId = null): string { return $this->locale; }
    public function __construct() {
        $this->chatId = -100123;
        $this->messageId = 42;
        $this->urlBase = 'http://transport.invalid';
        $this->db = new class {
            public object $pdo;
            public function __construct() { $this->pdo = new class { public function errorInfo() { return [null, null, null]; } }; }
            public function log() { return ''; }
        };
    }
    public function log($text) {}
    protected function send($url, $postString, $retries = 0) {
        $this->posts[] = $postString;
        return ['ok' => !($this->reject && isset($postString['rich_message'])), 'result' => ['message_id'=>count($this->posts)]];
    }
}

$lead = 'A **short introduction** & [source](https://example.test/intro).';
$rows = array_map(fn($i) => "Section $i. A paragraph with **some text**.", range(1, 129));
$table = "| Item | Value |\n| --- | --- |\n| One | [two](https://example.test/two) |";
$rows[11] .= "\n\n$table\n\n- first\n- second";
$rows[94] .= "\n\n```\nexample <p>\n```\n\n$table";
$text = $lead . "\n\n" . implode("\n\n", $rows);
$original = StringsHelper::preserveHtmlLineBreaksForRichMessage(StringsHelper::markdownToHtml($text));
$params = ['parse_mode'=>'markdown', 'reply'=>true, 'return_all'=>true];
$bot = new PreviewBot();
$bot->sendMessage($text, $params);
$post = $bot->posts[0];
$html = json_decode($post['rich_message'], true)['html'];
verifyPreview(count($bot->posts) === 1 && substr_count($html, '<details>') === 1 && substr_count($html, '<summary>') === 1, 'one collapsed body for a long, paragraph-heavy reply');
verifyPreview(str_starts_with($html, StringsHelper::markdownToHtml($lead)) && strpos($html, '<details>') < strpos($html, 'Section 1.'), 'short complete lead is visible');
verifyPreview(str_ends_with($html, '</details>') && preg_replace('~<details><summary>[^<]+</summary>|</details>~u', '', $html) === $original, 'removing the disclosure restores every byte including both tables, code and list');
verifyPreview(json_decode($post['reply_parameters'], true)['message_id'] === 42, 'reply target is unchanged');
$bot = new PreviewBot();
$bot->reject = true;
$bot->sendMessage($text, $params);
$plain = implode('', array_column($bot->posts, 'text'));
verifyPreview(!str_contains($plain, 'Читать далее') && substr_count($plain, 'Section ') === 129 && substr_count($plain, 'https://example.test/two') === 2, 'ordinary fallback omits the control but keeps all paragraphs and table links');
foreach (['short'=> $lead, 'big'=> $text . str_repeat('а', 4200), 'expanded'=> $text, 'multipart'=> $text . "\n\n" . $text] as $case=>$input) {
    $bot = new PreviewBot();
    $bot->sendMessage($input, $params + ['expand'=>$case === 'expanded']);
    verifyPreview(!str_contains(implode('', array_column($bot->posts, 'rich_message')), '<details>'), "$case keeps existing display policy");
}

foreach (['ru'=>'Читать далее', 'en'=>'Read more', 'es'=>'Leer más'] as $locale=>$label) {
    $bot = new PreviewBot();
    $bot->locale = $locale;
    $bot->sendMessage($text, $params);
    $html = json_decode($bot->posts[0]['rich_message'], true)['html'];
    verifyPreview(str_contains($html, "<summary>$label</summary>"), "localized summary: $locale");
}
$paragraphs = str_repeat('<p>ok</p>', 40);
verifyPreview(StringsHelper::replyPreviewOffset('<p>Привет</p>' . $paragraphs) === strlen('<p>Привет</p>'), 'UTF-8 lead uses an exact byte boundary');
foreach (['existing fold'=>$paragraphs . '<details><summary>x</summary>y</details>',
    'large lead'=>'<p>' . str_repeat('x', 351) . '</p>' . $paragraphs,
    'table first'=>'<table><tr><td>first</td></tr></table>' . $paragraphs,
    'short document'=>str_repeat('<p>ok</p>', 39)] as $case=>$input) {
    verifyPreview(StringsHelper::replyPreviewOffset($input) === null, "no new disclosure: $case");
}
foreach ([3, 4, 10] as $breaks) {
    $explicit = StringsHelper::markdownToHtml(str_repeat("Line  \n", $breaks) . "End\n\n" . implode("\n\n", array_slice($rows, 0, 40)));
    verifyPreview((StringsHelper::replyPreviewOffset($explicit) !== null) === ($breaks <= 3), "lead with $breaks Markdown hard breaks");
}
