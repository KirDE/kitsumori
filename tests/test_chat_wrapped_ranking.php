<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\ChatWrappedLexicon;

require dirname(__DIR__).'/vendor/autoload.php';

function checkRanking(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

/** Fixed message IDs and local dates keep comparisons reproducible. */
function rankExpressions(array $messages, array $profile = []): array
{
    $scan = new ChatWrappedLexicon($profile);
    $first = new DateTimeImmutable('2024-01-01 UTC');
    $sources = [];
    foreach (array_values($messages) as $i => $message) {
        $sources[$i + 1] = $message;
        $scan->record($message, 1000 + $i, $i + 1, $first->modify("+$i days"));
    }
    [$dna] = $scan->result();
    $labels = $scan->previewLabels($sources);
    $phrases = array_filter($labels, static fn($key) => str_starts_with($key, 'phrases'), ARRAY_FILTER_USE_KEY);
    return [array_values($phrases), $dna, $labels];
}

$ordinary = [
    'один раз', 'на самом деле', 'самом деле', 'в общем', 'вот это да', 'я не знаю',
    'en el que', 'a la que', 'de los que', 'lo que pasa', 'es que no', 'por la mañana',
    'a ver si', 'una vez más', 'por favor', 'creo que sí', 'muchas gracias',
    'one more time', 'at the same time', 'as a matter of fact', 'I think that', 'by the way',
];
$noise = array_merge(...array_fill(0, 9, $ordinary));
[$phrases, $dna] = rankExpressions($noise);
checkRanking(!$phrases, 'general conversation must not force a catchphrase');
checkRanking(!$dna['words'] && !$dna['months'], 'function words cannot fill vocabulary or topic slots');

foreach ([
    'медный дирижабль'=>['А вот медный дирижабль!', 'медный дирижабль снова', 'Где медный дирижабль?'],
    'luna de cobre'=>['la luna de cobre', 'una luna de cobre en el', 'con la luna de cobre y la'],
    'velvet turnip'=>['the velvet turnip', 'a velvet turnip for the', 'our velvet turnip'],
] as $expected => $posts) {
    [$phrases, $dna] = rankExpressions(array_merge($noise, $posts));
    checkRanking($phrases === [$expected], 'keep the substantive expression alone among frequent fillers');
    checkRanking($dna['phrases'][0]['start'] === count($noise) + 1 && $dna['phrases'][0]['authors'] === 3,
        'the selected expression keeps its own evidence');
}

// Hold N, co-occurrences, authors and dates fixed. Only the marginal word frequencies change.
$joint = array_fill(0, 12, 'green station');
[$tight] = rankExpressions(array_merge($joint, array_fill(0, 108, 'hello')));
[$loose] = rankExpressions(array_merge($joint, array_fill(0, 54, 'green'), array_fill(0, 54, 'station')));
checkRanking($tight === ['green station'] && !$loose, 'weak association rejected independently of raw repetition');
[$ranked] = rankExpressions(array_merge($joint, array_fill(0, 10, 'green'), array_fill(0, 10, 'station'),
    array_fill(0, 4, 'violet lantern'), array_fill(0, 84, 'hello')));
checkRanking($ranked === ['violet lantern','green station'], 'a tighter phrase beats wider but less specific adoption');

// Different first and last sightings. Neither shared dates nor matching substrings define word boundaries.
[$phrases, $dna, $labels] = rankExpressions(array_merge($noise, ['ледяной кит'],
    array_fill(0, 8, 'ледяной кит поёт'), ['ледяной кит'], array_fill(0, 4, 'ледяной китёнок')));
checkRanking($phrases === ['ледяной кит поёт','ледяной китёнок'], 'drop nested versions, keep distinct whole words');
checkRanking(!in_array('кит', [$labels['words0'] ?? null, $labels['words1'] ?? null], true),
    'a fragment of the selected phrase is not a second vocabulary finding');
[$phrases] = rankExpressions(array_merge(array_fill(0, 12, 'los zapatos de la'), array_fill(0, 12, 'el fuego en el'),
    array_fill(0, 12, 'eco eco eco')));
checkRanking(!$phrases, 'no article tails, one-word fragments or duplicated tokens');
[$phrases] = rankExpressions(['una luna de cobre','la luna de cobre','hoy luna de cobre'], ['luna de cobre']);
checkRanking($phrases === ['luna de cobre'], 'a stable phrase also works in a small group');
echo "chat_wrapped_ranking=passed\n";
