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

$bot = new LongRichBot();
$bot->sendMessage($ranking, ['parse_mode' => 'markdown', 'reply_to_message_id' => 42]);
check(count($bot->requests) === 1, 'folded ranking fits in one rich message');
$rich = json_decode($bot->requests[0]['rich_message'], true);
$document = new DOMDocument();
$document->loadHTML('<?xml encoding="UTF-8">' . $rich['html'], LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
$tables = $xpath->query('/html/body/table | /html/body/details/table');
check($tables->length === 2, 'preview and details each contain a rendered table');
check($xpath->evaluate('string(/html/body/details/summary)') === 'Читать далее', 'ranking retains the Rich Message disclosure');
$expectedRanks = [range(1, 14), range(15, 19)];
foreach ($tables as $index => $renderedTable) {
    $headers = $xpath->query('thead/tr/th', $renderedTable);
    check($headers->length === 3 && $headers->item(0)->textContent === 'Rank', "table $index has column headers");
    $ranks = [];
    foreach ($xpath->query('tbody/tr', $renderedTable) as $row) {
        $rank = (int)$xpath->evaluate('string(td[1][@align="right"])', $row);
        $ranks[] = $rank;
        check($xpath->evaluate('string(td[2]/strong)', $row) === "Entry $rank", "rank $rank keeps its own formatted row");
    }
    check($ranks === $expectedRanks[$index], "table $index contains the expected rows in order");
}
check($xpath->evaluate('string(/html/body/details/p/a/@href)') === 'https://example.test/ranking', 'text after the table stays in the disclosure');

function foldedMessageXPath(string $markdown): DOMXPath
{
    $bot = new LongRichBot();
    $bot->sendMessage($markdown, ['parse_mode' => 'markdown']);
    check(count($bot->requests) === 1, 'folded document fits in one rich message');
    $rich = json_decode($bot->requests[0]['rich_message'], true);
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $rich['html'], LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
}

$lines = array_map(static fn(int $n): string => sprintf('Line %03d.', $n), range(1, 100));
$cases = [
    'list' => ['- ' . implode("\n- ", $lines), 'ul/li', 16],
    'paragraph' => ['**' . implode("\n", $lines) . '**', 'p/strong', 16],
    'blockquote' => ['> ' . implode("\n> ", $lines), 'blockquote/p', 16],
    'fenced code' => ["~~~php\n" . implode("\n", $lines) . "\n~~~", 'pre/code[@class="language-php"]', 15],
    'indented code' => ['    ' . implode("\n    ", $lines), 'pre/code', 16],
];
foreach ($cases as $name => [$block, $path, $visibleCount]) {
    $xpath = foldedMessageXPath($table . "\n\n" . $block);
    $paths = ["/html/body/$path", "/html/body/details/$path"];
    $offset = 0;
    foreach ([$visibleCount, 100 - $visibleCount] as $part => $count) {
        $text = '';
        foreach ($xpath->query($paths[$part]) as $node) {
            $text .= $node->textContent . "\n";
        }
        preg_match_all('/Line \d{3}\./', $text, $matches);
        check($matches[0] === array_slice($lines, $offset, $count), "$name part $part preserves the expected lines and formatting");
        $offset += $count;
    }
}

$xpath = foldedMessageXPath($table . "\n\n7. " . implode("\n7. ", $lines));
check($xpath->evaluate('string(/html/body/details/ol/@start)') === '23', 'ordered list resumes its numbering after 16 visible items');

$nested = "7. List intro\n\n   > Quote intro\n   >\n   > | Rank | Entry |\n   > | ---: | --- |\n";
foreach (range(1, 19) as $rank) {
    $nested .= "   > | $rank | Entry $rank |\n";
}
$nested .= "8. Next item";
$xpath = foldedMessageXPath($nested);
foreach (['/html/body' => range(1, 14), '/html/body/details' => range(15, 19)] as $path => $expected) {
    $nestedTable = $path . '/ol[@start="7"]/li/blockquote/table';
    $ranks = [];
    foreach ($xpath->query($nestedTable . '/tbody/tr/td[1]') as $cell) {
        $ranks[] = (int)$cell->textContent;
    }
    check($ranks === $expected, 'nested table keeps its rows, list numbering and blockquote on both sides');
    check($xpath->evaluate('string(' . $nestedTable . '/thead/tr/th[1])') === 'Rank', 'nested table retains its header');
}
check($xpath->evaluate('normalize-space(/html/body/details/ol/li[2])') === 'Next item', 'ordered list resumes with the item after the nested table');
