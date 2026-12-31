<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\{ChatWrappedFindings, ChatWrappedStories};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function verifyStory(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT);
    INSERT INTO bot_users VALUES('A',1,'Ada'),('A',2,'Ben'),('A',3,'Cam'),('B',1,'Foreign')");
$bot = new Bot(['botName'=>'Synthetic', 'storageBotName'=>'A', 'botApiToken'=>'999:fixture',
    'botApiHost'=>'https://example.invalid'], new Medoo(['type'=>'sqlite', 'pdo'=>$pdo]));

$scan = new ChatWrappedFindings();
$start = new DateTimeImmutable('2025-01-01 10:00:00 UTC');
foreach ([1, 2, 3] as $id) {
    $scan->record(1, $id, 'text', '', $start, 0, 0, null);
}
for ($id = 4; $id <= 15; ++$id) {
    $user = $id % 2 ? 1 : 2;
    $scan->record($user, $id, 'text', '', $start, $id - 1, 3 - $user, $start);
}
for ($i = 0; $i < 32; ++$i) {
    $scan->record(3, 20 + $i, 'text', '', $start, 2, 1, $start);
}
foreach (['new_chat_title', 'forum_topic_created', 'video_chat_started', 'pinned_message'] as $i => $type) {
    for ($j = 0; $j < 220; ++$j) { $scan->event($type, 100 + 220 * $i + $j); }
}
for ($i = 0; $i < 214; ++$i) {
    $text = in_array($i, [0,1,100,101], true) ? 'private recurring phrase' : '';
    $scan->record(1 + $i % 3, 1000 + $i, 'text', $text, $start->modify("+$i days")->setTime(21, 1), 0, 0, null);
}
$scan->record(2, 1500, 'text', '', $start->modify('+318 days'), 1, 1, $start);
$data = ['year'=>2025, 'days'=>215, 'peak_source'=>51] + $scan->result();
verifyStory($data['facts']['magnet']['solo'] && $data['facts']['magnet']['value'] === 32,
    'one prolific responder is not a crowd');
verifyStory($data['facts']['revival']['value'] === 318 && $data['facts']['ritual']['value'] === 214,
    'calendar gaps and days at the same clock minute');
foreach (['ru'=>'318 дней спустя', 'en'=>'318 days later', 'es'=>'318 días después'] as $locale => $later) {
    $stories = new ChatWrappedStories($bot, -10098765, $locale);
    $edition = $stories->build($data, null);
    $reversed = ['facts'=>array_reverse($data['facts'], true)] + $data;
    verifyStory(!$edition['edited'] && $edition === $stories->build($reversed, null), 'stable local order');
    $pages = array_column($edition['pages'], null, 'section');
    [$heading, $line] = $pages['talk']['rows'][0];
    verifyStory($heading === $later && str_contains($line, '01.01') && str_contains($line, '15.11'),
        'the sequel beats volume and retains both dates');
    [$heading, $line] = $pages['events']['rows'][0];
    verifyStory($heading === '21:01' && str_contains($line, '214') && str_contains($line, '215'),
        'minute habit beats service activity, with the active-day denominator');
    verifyStory(count($pages['talk']['rows']) === 3 && count($pages['events']['rows']) === 3,
        'keep the short list');
    foreach ([1,1500,1213,1000,1001,1100,1101] as $id) {
        verifyStory(str_contains($edition['caption'], "/98765/$id\""), 'evidence for both sides of each gap and ritual');
    }
    verifyStory(!str_contains($edition['caption'], '/98765/2"') && !str_contains($edition['caption'], '/98765/760"'),
        'no links left over from displaced rows');
    $json = json_encode($edition, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    verifyStory(!str_contains($json, 'Foreign') && !str_contains($json, 'private recurring phrase')
        && str_contains($json, 'Ada + Ben'), 'names stay scoped, no quotes');
    if ($locale === 'ru') {
        foreach (['второй сезон', 'Хоть часы сверяй', 'Чья подача', 'из самого длинного отпуска'] as $quip) {
            verifyStory(str_contains($json, $quip), 'local copy follows the finding');
        }
    }
}

$small = new ChatWrappedFindings();
$small->record(1, 1, 'text', '', $start, 0, 0, null);
$small->record(2, 2, 'text', '', $start, 1, 1, $start);
$small->record(2, 3, 'text', '', $start->modify('+1 day'), 1, 1, $start);
$small->record(3, 4, 'text', '', $start->modify('+2 days'), 0, 0, null);
$sample = ['year'=>2025, 'days'=>3, 'peak_source'=>2] + $small->result();
$sample['gif'] = ['leader'=>['count'=>3, 'authors'=>1, 'days'=>3, 'first'=>'2025-01-01',
    'last'=>'2025-01-03', 'source'=>5], 'identified'=>6, 'total'=>7, 'unique'=>2, 'ties'=>2];
$stories = new ChatWrappedStories($bot, -10098765, 'ru');
$edition = $stories->build($sample, null);
$json = json_encode($edition, JSON_UNESCAPED_UNICODE);
foreach (['1 день спустя','от одного человека','1 человек','3 дня подряд','6 из 7','3 раза','2 ответа'] as $needle) {
    verifyStory(str_contains($json, $needle), 'sparse or tied evidence: '.$needle);
}
foreach (['второй сезон', 'Хоть часы сверяй', 'Открыть GIF года'] as $claim) {
    verifyStory(!str_contains($json, $claim), 'short gaps, weak habits and incomplete results stay qualified');
}
$sample['gif']['leader']['last'] = '2025-01-04';
verifyStory(!str_contains(json_encode($stories->build($sample, null), JSON_UNESCAPED_UNICODE), 'подряд'),
    'distinct days do not imply a streak');
echo "chat_wrapped_stories=passed\n";
