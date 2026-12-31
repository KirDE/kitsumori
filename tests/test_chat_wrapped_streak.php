<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\{ChatWrappedFindings, ChatWrappedLexicon, ChatWrappedStories};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function checkStreak(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE bot_users(bot_name TEXT,user_id INTEGER,user_first_name TEXT)');
$bot = new Bot(['botName'=>'Synthetic','storageBotName'=>'A','botApiToken'=>'999:fixture',
    'botApiHost'=>'https://example.invalid'], new Medoo(['type'=>'sqlite','pdo'=>$pdo]));
$first = new DateTimeImmutable('2024-02-27 21:00:00 UTC');
foreach ([1,2] as $gap) {
    $lexicon = new ChatWrappedLexicon();
    $scan = new ChatWrappedFindings($lexicon);
    $sources = [];
    // Seven messages on six dates across leap day. In the second case skip February 29.
    foreach ([10=>0,11=>0,20=>1,30=>2,40=>3,50=>4,60=>5] as $id=>$offset) {
        $day = $offset >= 2 ? $offset + $gap - 1 : $offset;
        $sources[$id] = 'По крайней мере, лунный карась!';
        $scan->record(1 + $offset % 3, $id, 'text', $sources[$id], $first->modify("+$day days"), 0, 0, null);
    }
    $data = ['year'=>2024, 'days'=>6, 'peak_source'=>11] + $scan->result();
    $labels = $lexicon->previewLabels($sources);
    $p = $data['meme'];
    checkStreak($p['gap'] === $gap && $p['days'] === 6 && $p['count'] === 7, 'distinct local dates');
    checkStreak(count($data['dna']['phrases']) === 1 && $labels['phrases0'] === 'лунный карась',
        'discard discourse marker and retain the independent phrase');
    checkStreak(isset($p['before'], $p['return'], $p['return_day']) === ($gap === 2), 'only actual gaps have returns');
    foreach ([false,true] as $named) {
        $pdo->exec('DELETE FROM bot_users');
        if ($named) {
            $pdo->exec("INSERT INTO bot_users VALUES('A',1,'Ada'),('A',2,'Ben'),('A',3,'Cam')");
        }
        foreach (['ru'=>['6 дней подряд','паузы','Возвращение'], 'en'=>['6 days in a row','break','Comeback'],
            'es'=>['6 días seguidos','pausa','Regreso']] as $locale=>[$heading,$pause,$return]) {
            $stories = new ChatWrappedStories($bot, -10098765, $locale);
            foreach ([[], $labels] as $preview) {
                $edition = $stories->build($data, null, $preview);
                $page = array_column($edition['pages'], null, 'section')['meme'];
                $caption = $edition['caption'];
                $copy = json_encode($page, JSON_UNESCAPED_UNICODE).$caption;
                checkStreak(str_contains($caption, '/98765/10"') && str_contains($caption, '/98765/60"'),
                    'first and last sources');
                if ($gap === 1) {
                    checkStreak($page['rows'][2][0] === $heading && !str_contains($copy, $pause)
                        && !str_contains($copy, $return), 'no pause or comeback in a daily run');
                    if ($named) {
                        checkStreak(str_contains($page['rows'][$preview ? 0 : 1][1], $preview ? 'Ben' : 'Cam'),
                            'distinguish pickup from final sender');
                    }
                } else {
                    checkStreak(str_contains($caption, $return) && str_contains($caption, '/98765/20"')
                        && str_contains($caption, '/98765/30"') && !str_contains($copy, $heading),
                        'preserve both sides of a real gap');
                }
            }
        }
    }
}
echo "chat_wrapped_streak=passed\n";
