<?php
declare(strict_types=1);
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

// Match the real failure shape: a completed ~30k-character Cyrillic profile
// with headings and many paragraphs, formerly sent as one oversized payload.
$paragraphs = [];
for ($i = 0; $i < 90; $i++) {
    $paragraphs[] = 'Раздел-' . $i . ' ' . str_repeat('Жизнь и увлечения пользователя. ', 10) . ' Конец-' . $i;
}
$text = "# Подробный портрет\n\n" . implode("\n\n", $paragraphs) . "\n\nПоследняя мысль без обрезки.";
$normalize = static fn(string $value): string => preg_replace('/\s+/u', '', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
foreach (['markdown', 'html'] as $format) {
    $bot = new LongRichBot();
    $input = $format === 'markdown' ? $text : StringsHelper::markdownToHtml($text);
    $responses = $bot->sendMessage($input, ['parse_mode' => $format, 'reply_to_message_id' => 42, 'reply_markup' => '{"inline_keyboard":[]}', 'return_all' => true]);
    $joined = '';
    check(count($bot->requests) === 3 && count($responses) === count($bot->requests), "$format packs the complete long response into three parts without hidden pagination");
    foreach ($bot->requests as $i => $request) {
        $rich = json_decode($request['rich_message'], true);
        $body = $rich['html'] ?? $rich['markdown'];
        check(mb_strlen($body, 'UTF-8') < 15500, "$format part $i stays below the conservative rich payload bound");
        $joined .= $body;
        check($request['chat_id'] === -100123 && ($i === 0 ? json_decode($request['reply_parameters'], true)['message_id'] === 42 && isset($request['reply_markup']) : !isset($request['reply_parameters']) && !isset($request['reply_markup'])), "$format part $i preserves destination and first-part reply/keyboard semantics");
    }
    check(!preg_match('~<(?:details|summary)\b~i', $joined), "$format leaves the preview to Telegram in every part");
    $actual = $normalize($joined);
    $expected = $normalize(StringsHelper::markdownToHtml($text));
    check($actual === $expected, "$format preserves every paragraph in order, exactly once, including the final sentence");
}
foreach (['markdown', 'html'] as $format) {
    $bot = new LongRichBot();
    $lines = array_map(static fn(int $i): string => "Answer $i.", range(1, 25));
    $bot->sendMessage(implode("\n", $lines), ['parse_mode' => $format, 'reply' => true]);
    check(count($bot->requests) === 1 && isset($bot->requests[0]['reply_parameters']), "$format long answer remains one reply");
    $rich = json_decode($bot->requests[0]['rich_message'], true);
    $body = $rich['html'];
    check(!preg_match('~<(?:details|summary)\b~i', $body), "$format has no automatic Read more block");
    check($normalize($body) === $normalize(implode('', $lines)), "$format keeps all 25 lines in order");
}
$bot = new LongRichBot();
$bot->sendMessage('Короткий ответ.', ['parse_mode' => 'markdown', 'reply' => true]);
check(count($bot->requests) === 1 && isset($bot->requests[0]['reply_parameters']), 'short answer remains a single replied-to rich message');
$bot = new LongRichBot(); $bot->failRich = true;
$bot->sendMessage('Ответ при недоступном rich transport.', ['parse_mode' => 'markdown', 'reply' => true]);
check(count($bot->requests) === 2 && $bot->requests[1]['text'] === 'Ответ при недоступном rich transport.' && $bot->requests[1]['reply_to_message_id'] === 42, 'existing plain-text fallback and reply are preserved');

$bot = new LongRichBot();
$stats = "<b>Daily statistics</b>\n";
for ($i=0;$i<100;$i++) { $stats .= '<a href="tg://user?id='.(10000+$i).'">Member-'.$i.'</a> — '.str_repeat('message ',10)."\n"; }
$responses=$bot->sendMessage($stats,['expand'=>true,'return_all'=>true]);
check(count($responses)>1,'expanded statistics uses multiple ordinary messages when necessary');
$joined='';
foreach ($bot->requests as $request) {
    check(isset($request['text'])&&!isset($request['rich_message']),$request['text']!==''?'expanded statistics uses ordinary text transport':'nonempty statistics');
    check(!isset($request['reply_markup'])&&!isset($request['disable_notification']),'statistics is not hidden behind buttons or sent silently');
    check(mb_strlen(html_entity_decode(strip_tags($request['text']),ENT_QUOTES|ENT_HTML5,'UTF-8'),'UTF-8')<=4000&&!str_contains($request['text'],'<details'),'statistics stays within ordinary Telegram limits without collapsed blocks');
    $joined.=$request['text'];
}
check($normalize($joined)===$normalize($stats),'every statistics line remains visible in order');
check(substr_count($joined,'tg://user?id=')===100,'every user mention survives splitting');

$bot=new LongRichBot();
$research="# Evidence\n\n".str_repeat("- A < B & C [source](https://example.test/message)\n",120);
$bot->sendMessage($research,['expand'=>true,'parse_mode'=>'markdown','reply'=>true]);
$joined='';foreach($bot->requests as $request){
 check(!isset($request['rich_message'])&&!isset($request['reply_markup']),'research answer is fully visible ordinary transport');
 check(!preg_match('~</?(?:p|ul|ol|li|h[1-6]|details)\b~i',$request['text']),'ordinary research delivery contains only Bot API supported HTML');
 $joined.=$request['text'];
}
check(str_contains($joined,'&lt;')&&str_contains($joined,'&amp;'),'research delivery preserves escaped literal angle brackets and ampersands');

$bot=new LongRichBot();$bot->sendMessage("```\n".str_repeat("multiline code block \n",500)."```",['expand'=>true,'parse_mode'=>'markdown']);
foreach($bot->requests as $r)check(substr_count($r['text'],'<pre>')===substr_count($r['text'],'</pre>'),'research code blocks remain balanced in every visible chunk');
