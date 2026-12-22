<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../Bot.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\StringsHelper;

function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    echo "PASS: $label\n";
}
final class LongRichBot extends Bot {
    public array $requests = [];
    public bool $failRich = false;
    public function __construct() {
        $this->chatId = -100123; $this->messageId = 42; $this->urlBase = 'http://transport.invalid';
        $this->db = new class {
            public object $pdo;
            public function __construct() { $this->pdo = new class { public function errorInfo() { return [null, null, null]; } }; }
            public function log() { return ''; }
        };
    }
    public function log($text) {}
    protected function send($url, $postString, $retries = 0) {
        $this->requests[] = $postString;
        if ($this->failRich && str_ends_with($url, '/sendRichMessage')) { return ['ok' => false]; }
        return ['ok' => true, 'result' => ['message_id' => 100 + count($this->requests)]];
    }
}

// Rich markdown is passed unchanged: pipes render as a table; code stays literal.
$table = "| Period | Event | CMU |\n| --- | --- | ---: |\n| November | Example & Test | 30 000 |";
$bot = new LongRichBot();
$bot->sendMessage($table, ['parse_mode'=>'markdown','reply_to_message_id'=>42]);
$rich=json_decode($bot->requests[0]['rich_message'],true);
check($rich['markdown']===$table, 'table reaches rich transport unchanged and not fenced');
check(json_decode($bot->requests[0]['reply_parameters'],true)['message_id']===42, 'table preserves reply');
$code="```php\necho 42;\n```";
$bot = new LongRichBot();$bot->sendMessage($code,['parse_mode'=>'markdown']);
check(json_decode($bot->requests[0]['rich_message'],true)['markdown']===$code,'actual requested programming code is not rewritten');
$bot = new LongRichBot();$bot->failRich=true;$bot->sendMessage($table,['parse_mode'=>'markdown','reply_to_message_id'=>42]);
check($bot->requests[1]['text']===$table && $bot->requests[1]['reply_to_message_id']===42,'transport failure retains table content and reply');

$ranking = "# Ranking\n\nResults for the period.\n\n| Rank | Entry | Score |\n| ---: | --- | ---: |\n";
for ($rank = 1; $rank <= 19; $rank++) {
    $ranking .= "| $rank | **Entry $rank** | " . (100 - $rank) . " |\n";
}
$ranking .= "\n[Source](https://example.test/ranking)";

function richMessageXPath(string $markdown): DOMXPath
{
    $bot = new LongRichBot();
    $bot->sendMessage($markdown, ['parse_mode' => 'markdown']);
    check(count($bot->requests) === 1, 'complete document fits in one rich message');
    $rich = json_decode($bot->requests[0]['rich_message'], true);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $rich['html'], LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    check($xpath->query('//details | //summary')->length === 0, 'only Telegram controls the preview');
    return $xpath;
}

$xpath = richMessageXPath($ranking);
check($xpath->query('/html/body/table')->length === 1, 'ranking is a single uninterrupted table');
$headers = $xpath->query('/html/body/table/thead/tr/th');
check($headers->length === 3 && $headers->item(0)->textContent === 'Rank', 'ranking retains column headers');
$ranks = [];
foreach ($xpath->query('/html/body/table/tbody/tr') as $row) {
    $rank = (int)$xpath->evaluate('string(td[1][@align="right"])', $row);
    $ranks[] = $rank;
    check($xpath->evaluate('string(td[2]/strong)', $row) === "Entry $rank", "rank $rank keeps its own formatted row");
}
check($ranks === range(1, 19), 'all 19 rows stay in order');
check($xpath->evaluate('string(/html/body/table/following-sibling::p/a/@href)') === 'https://example.test/ranking', 'source link follows the table');

$lines = array_map(static fn(int $n): string => sprintf('Line %03d.', $n), range(1, 100));
$cases = [
    'list' => ['- ' . implode("\n- ", $lines), 'ul/li'],
    'paragraph' => ['**' . implode("\n", $lines) . '**', 'p/strong'],
    'blockquote' => ['> ' . implode("\n> ", $lines), 'blockquote/p'],
    'fenced code' => ["~~~php\n" . implode("\n", $lines) . "\n~~~", 'pre/code[@class="language-php"]'],
    'indented code' => ['    ' . implode("\n    ", $lines), 'pre/code'],
    'ordered list' => ['7. ' . implode("\n7. ", $lines), 'ol[@start="7"]/li'],
];
foreach ($cases as $name => [$block, $path]) {
    $xpath = richMessageXPath($table . "\n\n" . $block);
    $text = '';
    foreach ($xpath->query("/html/body/$path") as $node) {
        $text .= $node->textContent . "\n";
    }
    preg_match_all('/Line \d{3}\./', $text, $matches);
    check($matches[0] === $lines, "$name preserves all 100 lines and formatting");
}

$nested = "7. List intro\n\n   > Quote intro\n   >\n   > | Rank | Entry |\n   > | ---: | --- |\n";
foreach (range(1, 19) as $rank) {
    $nested .= "   > | $rank | Entry $rank |\n";
}
$nested .= "8. Next item";
$xpath = richMessageXPath($nested);
$nestedTable = '/html/body/ol[@start="7"]/li/blockquote/table';
$ranks = [];
foreach ($xpath->query($nestedTable . '/tbody/tr/td[1]') as $cell) {
    $ranks[] = (int)$cell->textContent;
}
check($ranks === range(1, 19), 'nested table keeps its rows, list numbering and blockquote');
check($xpath->evaluate('string(' . $nestedTable . '/thead/tr/th[1])') === 'Rank', 'nested table retains its header');
check($xpath->evaluate('normalize-space(/html/body/ol/li[2])') === 'Next item', 'ordered list continues after the nested table');


$quiz = "# Quick quiz\n\nReveal each answer.\n\n";
foreach (range(1, 10) as $n) {
    $quiz .= "$n. Вопрос $n? ||Ответ **$n**.||\n\n";
}
$xpath = richMessageXPath($quiz);
check($xpath->query('//tg-spoiler')->length === 10, 'ten separate answer spoilers');
foreach (range(1, 10) as $n) {
    $item = "/html/body/ol/li[$n]";
    check($xpath->evaluate("normalize-space($item)") === "Вопрос $n? Ответ $n."
        && $xpath->evaluate("string($item//tg-spoiler)") === "Ответ $n."
        && $xpath->evaluate("string($item//tg-spoiler/strong)") === (string)$n,
        "question $n stays visible and only its formatted answer is hidden");
}
$sample = '||one|| and ||two||, `||literal||`, \|\|escaped\|\|, a || b, ||unfinished';
$html = StringsHelper::markdownToHtml($sample . "\n\n```\n||code||\n```");
check(substr_count($html, '<tg-spoiler>') === 2 && str_contains($html, '<tg-spoiler>one</tg-spoiler> and <tg-spoiler>two</tg-spoiler>'), 'adjacent spoilers remain independent');
check(str_contains($html, '<code>||literal||</code>') && str_contains($html, '<pre><code>||code||')
    && str_contains($html, '||escaped||, a || b, ||unfinished'), 'code, escapes, logical OR and unpaired markers remain literal');
check(str_contains(StringsHelper::ordinaryMarkdownToHtml('Answer: ||hidden||'), '<tg-spoiler>hidden</tg-spoiler>'), 'ordinary Markdown conversion preserves spoilers too');
$bot = new LongRichBot();
$bot->sendMessage('Question? ||Answer||', ['parse_mode' => 'markdown']);
check(json_decode($bot->requests[0]['rich_message'], true)['markdown'] === 'Question? ||Answer||', 'short rich Markdown retains native Telegram spoilers');


foreach (['|||one|||', '||||two||||', '|||three||', '||four|||'] as $literal) {
    check(StringsHelper::markdownToHtml($literal) === "<p>$literal</p>", 'non-pair pipe runs remain literal: ' . $literal);
}
check(StringsHelper::markdownToHtml('|||x||| ||ok||') === '<p>|||x||| <tg-spoiler>ok</tg-spoiler></p>', 'invalid runs do not suppress a later pair');
foreach (['Question? ||A & B||', $quiz] as $idx => $input) {
    $bot = new LongRichBot();
    $bot->failRich = true;
    $bot->sendMessage($input, ['parse_mode' => 'markdown', 'reply_to_message_id' => 42]);
    $fallback = $bot->requests[1];
    check($fallback['parse_mode'] === 'HTML' && $fallback['reply_to_message_id'] === 42,
        'ordinary spoiler fallback keeps reply metadata');
    check(substr_count($fallback['text'], '<tg-spoiler>') === ($idx ? 10 : 1)
        && str_contains($fallback['text'], $idx ? '<tg-spoiler>Ответ <b>10</b>.</tg-spoiler>' : '<tg-spoiler>A &amp; B</tg-spoiler>'),
        'rich failure preserves hidden answers in ordinary HTML');
}

$bot = new LongRichBot();
$bot->failRich = true;
$bot->sendMessage("1. Что? ||А||\n2. Где? ||Б||\n[Источник](https://example.test/quiz)", ['parse_mode' => 'markdown']);
$fallback = $bot->requests[1]['text'];
check(str_contains($fallback, '1. Что? <tg-spoiler>А</tg-spoiler>')
    && str_contains($fallback, '2. Где? <tg-spoiler>Б</tg-spoiler>')
    && str_contains($fallback, '<a href="https://example.test/quiz">Источник</a>'), 'fallback retains numbering and linked source');

$bot = new LongRichBot();
$bot->sendMessage(str_repeat("Q? ||A||\n", 480), ['parse_mode' => 'markdown', 'reply' => true]);
$joined = '';
foreach ($bot->requests as $i => $request) {
    $body = json_decode($request['rich_message'], true)['html'];
    check(mb_strlen($body, 'UTF-8') <= 15000 && isset($request['reply_parameters']) === ($i === 0), 'final formatted part fits, only first part replies');
    check(substr_count($body, '<tg-spoiler>') === substr_count($body, '</tg-spoiler>'), 'each part balances its spoilers');
    $joined .= $body;
}
check(substr_count($joined, '<tg-spoiler>A</tg-spoiler>') === 480 && substr_count($joined, '<br>') === 479, 'all quiz answers and breaks reach transport');


check(StringsHelper::markdownToHtml('||one||||two||') === '<p><tg-spoiler>one</tg-spoiler><tg-spoiler>two</tg-spoiler></p>', 'touching spoilers stay independent');
foreach ([15000, 3500] as $limit) {
    $input = str_repeat('x', $limit - 40) . ' ||answer-12345||';
    $chunks = StringsHelper::splitRenderedHtml(StringsHelper::markdownToHtml($input), $limit);
    check(count($chunks) === 2 && str_contains($chunks[1], '<tg-spoiler>answer-12345</tg-spoiler>'), 'a short spoiler moves as one unit');
    $input = '[||hidden||](https://example.test/' . str_repeat('a', $limit - 50) . ')';
    $chunks = StringsHelper::splitRenderedHtml(StringsHelper::markdownToHtml($input), $limit);
    check(str_contains(implode('', $chunks), '<tg-spoiler>hidden</tg-spoiler>'), 'an oversized enclosing link cannot expose its spoiler');
}
$items = array_map(static fn(int $i): string => "$i. Item-$i " . str_repeat('x', 100) . " ||secret-$i||", range(1, 140));
$chunks = StringsHelper::splitRenderedHtml(StringsHelper::markdownToHtml(implode("\n", $items)), 15000);
$next = 1;
foreach ($chunks as $i => $chunk) {
    check(mb_strlen($chunk, 'UTF-8') <= 15000 && (!$i || str_starts_with($chunk, '<ol start="' . $next . '">')),
        'ordered lists retain their next item number across transport parts');
    $next += substr_count($chunk, '<li>');
}
check($next === 141, 'all 140 items delivered once');


$bot = new LongRichBot();
$bot->failRich = true;
$all = $bot->sendMessage(str_repeat("Q? ||A||\n", 150), ['parse_mode' => 'markdown', 'return_all' => true]);
check(count($bot->requests) > 2 && array_column(array_column($all, 'result'), 'message_id') === range(102, 100 + count($bot->requests)),
    'return_all includes the ID of every fallback part for cleanup');
$bot = new LongRichBot();
$bot->failRich = true;
$bot->sendMessage('[||' . str_repeat('x', 300) . '||](https://example.test/' . str_repeat('a', 3410) . ')', ['parse_mode' => 'markdown']);
check(count($bot->requests) === 2 && trim($bot->requests[1]['text']) === '<tg-spoiler>' . str_repeat('x', 300) . '</tg-spoiler>',
    'an oversized URL does not multiply fallback sends');
$first = '1. ' . str_repeat('x', 14981);
check(count(StringsHelper::splitRenderedHtml(StringsHelper::markdownToHtml($first), 15000)) === 1, 'no whitespace-only continuation');
$chunks = StringsHelper::splitRenderedHtml(StringsHelper::markdownToHtml($first . "\n2. revealed ||answer||"), 15000);
check(count($chunks) === 2 && str_starts_with($chunks[1], '<ol start="2"><li>revealed'), 'list ordinal advances on the exact boundary');


check(StringsHelper::markdownToHtml('||Ответ 1.||||Ответ 2.||') === '<p><tg-spoiler>Ответ 1.</tg-spoiler><tg-spoiler>Ответ 2.</tg-spoiler></p>',
    'punctuation does not merge touching answers');
$bot = new LongRichBot();
$bot->sendMessage('~~~' . str_repeat('a', 14952) . "\n" . str_repeat('x', 1200) . "\n~~~", ['parse_mode' => 'markdown']);
check(count($bot->requests) === 1 && str_contains(json_decode($bot->requests[0]['rich_message'], true)['html'], '<code>' . str_repeat('x', 1200)),
    'oversized code language hint does not multiply sends or discard code');

$bot = new LongRichBot();
$bot->sendMessage(str_repeat("1. Q?  \n   ||А||\n", 11), ['parse_mode' => 'markdown']);
$body = json_decode($bot->requests[0]['rich_message'], true)['html'];
check(substr_count($body, '<br') === 11 && substr_count($body, '<tg-spoiler>А</tg-spoiler>') === 11,
    'explicit Markdown breaks before quiz answers are not doubled');


check(StringsHelper::markdownToHtml('||Да!||или||Нет!||') === '<p><tg-spoiler>Да!</tg-spoiler>или<tg-spoiler>Нет!</tg-spoiler></p>',
    'an unspaced conjunction stays outside both spoilers');
$bot = new LongRichBot();
$bot->failRich = true;
$bot->sendMessage('Q? ||![Paris](https://example.test/paris.png)||', ['parse_mode' => 'markdown']);
check(str_contains($bot->requests[1]['text'], '<tg-spoiler><a href="https://example.test/paris.png">Paris</a></tg-spoiler>'),
    'fallback keeps a hidden image caption and source as a safe link');
check(!str_contains(StringsHelper::ordinaryMarkdownToHtml('||![Alt](javascript:alert)||'), 'javascript:'), 'image fallback rejects unsafe sources');


$bot = new LongRichBot();
$bot->failRich = true;
$bot->sendMessage(str_repeat("Q? ||`42`||\n", 21), ['parse_mode' => 'markdown']);
check(substr_count($bot->requests[1]['text'], '<tg-spoiler>42</tg-spoiler>') === 21, 'ordinary spoiler takes precedence over inline code');
check(StringsHelper::ordinaryMarkdownToHtml('||[![Paris](https://img.test/1)](https://url.test/1)||') === '<tg-spoiler><a href="https://url.test/1">Paris</a></tg-spoiler>',
    'linked images keep a single outer link in ordinary spoilers');


foreach (['https://example.test/answer', '/example_command', '@SomeUsername'] as $token) {
    $bot = new LongRichBot();
    $url = str_starts_with($token, 'https:');
    $bot->sendMessage(str_repeat('word ', $url ? 2996 : 2997) . $token . ' text for quiz ||answer||', ['parse_mode' => $url ? 'html' : 'markdown']);
    check(count($bot->requests) === 2 && str_contains(json_decode($bot->requests[1]['rich_message'], true)['html'], $token),
        'whole URL, command or mention moves to the next part');
}


$bot = new LongRichBot();
$bot->sendMessage(str_repeat('a', 14993) . "\n\n" . str_repeat('b', 14993), ['parse_mode' => 'markdown']);
check(count($bot->requests) === 2, 'two full paragraphs do not create an empty middle message');
$bot = new LongRichBot();
$bot->failRich = true;
$bot->sendMessage(str_repeat('a', 3500) . "\n\n||" . str_repeat('b', 3475) . '||', ['parse_mode' => 'markdown']);
check(count($bot->requests) === 3 && $bot->requests[2]['text'] === '<tg-spoiler>' . str_repeat('b', 3475) . '</tg-spoiler>',
    'ordinary fallback omits an isolated whitespace separator and preserves the full answer');


foreach ([str_repeat('x', 17) . ' [Source](https://example.test/answer)', str_repeat('x', 40) . ' ||Answer||'] as $i => $tail) {
    $bot = new LongRichBot();
    $bot->sendMessage(str_repeat("Question? ||Answer||\n", 82) . $tail, ['parse_mode' => 'markdown', 'expand' => true]);
    $expanded = implode('', array_column($bot->requests, 'text'));
    check(substr_count($expanded, '<tg-spoiler>Answer</tg-spoiler>') === 82 + $i
        && ($i === 1 || str_contains($expanded, '<a href="https://example.test/answer">Source</a>')),
        'expanded Markdown keeps complete links and answer spoilers at a boundary');
}

// A research reply is normally expanded, but sendMessage cannot render tables.
$research = "# Overview\n\n" . str_repeat("Paragraph.\n\n", 20) . "| Term | Score |\n|---|---|\n";
foreach (range(1, 7) as $i) {
    $research .= "| **Term $i** | $i |\n";
}
$research .= "\n[Source](https://example.test/research)\n\nEnd.";
$options = ['parse_mode' => 'markdown', 'expand' => true, 'reply_to_message_id' => 42, 'nopreview' => true, 'return_all' => true];
$bot = new LongRichBot();
$receipts = $bot->sendMessage($research, $options);
check(count($receipts) === 1 && count($bot->requests) === 1 && isset($bot->requests[0]['rich_message']), 'expanded table uses one rich reply');
$payload = $bot->requests[0];
$html = json_decode($payload['rich_message'], true)['html'];
check(substr_count($html, '<table>') === 1 && substr_count($html, '<th>') === 2 && substr_count($html, '<td>') === 14
    && str_contains($html, '<strong>Term 7</strong>') && str_contains($html, 'https://example.test/research') && str_contains($html, 'End.'),
    'expanded answer keeps both columns, all seven rows, formatting, link and final paragraph');
check(json_decode($payload['reply_parameters'], true)['message_id'] === 42 && !isset($payload['reply_markup']) && !str_contains($html, '<details'),
    'expanded table remains a reply without bot navigation or disclosure');
$bot = new LongRichBot();
$bot->failRich = true;
$bot->sendMessage($research, $options);
$plain = $bot->requests[1];
check($plain['parse_mode'] === 'HTML' && $plain['reply_to_message_id'] === 42 && isset($plain['disable_web_page_preview'])
    && substr_count($plain['text'], ' | ') === 8 && str_contains($plain['text'], '<b>Term 7</b> | 7')
    && str_contains($plain['text'], 'https://example.test/research') && !str_contains($plain['text'], '<table'),
    'fallback keeps cells on a single line per row and retains safe links and reply metadata');
$bot = new LongRichBot();
$bot->sendMessage("```\n$research\n```\n\nA | B", $options);
check(isset($bot->requests[0]['text']) && !isset($bot->requests[0]['rich_message']), 'fenced table syntax and literal pipes do not switch expanded transport');

$compact = substr($research, strpos($research, '| Term'));
$bot = new LongRichBot();
$bot->sendMessage(str_repeat('word ', 2950) . "\n\n" . $compact, $options);
$chunks = array_map(static fn($r) => json_decode($r['rich_message'], true)['html'], $bot->requests);
check(count($chunks) === 2 && !str_contains($chunks[0], '<table>') && substr_count($chunks[1], '<tr>') === 8,
    'a table that fits moves intact to the next rich part');

$large = "| Item | Value |\n|---|---|\n";
foreach (range(1, 400) as $i) {
    $large .= "| **Item $i** | value $i |\n";
}
$bot = new LongRichBot();
$bot->failRich = true;
$bot->sendMessage($large . "\n" . str_repeat('word ', 3000) . "\n\n[Source](https://example.test/answer)", $options);
$richRows = $ordinaryRows = [];
$fallback = '';
foreach ($bot->requests as $request) {
    if (isset($request['rich_message'])) {
        $chunk = json_decode($request['rich_message'], true)['html'];
        check(mb_strlen($chunk) <= 15000, 'rich part stays within its limit');
        preg_match_all('~<tr>\s*<td><strong>Item (\d+)</strong></td>\s*<td>value \1</td>\s*</tr>~', $chunk, $matches);
        array_push($richRows, ...array_map('intval', $matches[1]));
    } else {
        check(mb_strlen($request['text']) <= 3500, 'ordinary part stays within its limit');
        preg_match_all('~<b>Item (\d+)</b> \| value \1~', $request['text'], $matches);
        array_push($ordinaryRows, ...array_map('intval', $matches[1]));
        $fallback .= $request['text'];
    }
}
check($richRows === range(1, 400) && $ordinaryRows === $richRows, 'large table splits between rows on both transports');
check(str_contains($fallback, '<a href="https://example.test/answer">Source</a>'), 'expanded fallback retains the source in a later part without a table');
