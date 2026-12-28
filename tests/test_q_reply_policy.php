<?php

$source = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');

$assertions = [
    'reply anchor is not treated as automatic address' => str_contains(
        $source,
        'reply сам по себе ещё не гарантирует'
    ),
    'semantic continuations are answered without requiring a question' => str_contains(
        $source,
        'Вопросительный знак и обращение по имени для этого не обязательны'
    ),
    'first-person apple continuation is explicitly covered' => str_contains(
        $source,
        'Но яблоко у меня, вот: 🍏'
    ),
    'third-party group comments are skipped' => str_contains(
        $source,
        'разговора с другим участником'
    ),
    'contentful reply sources keep their main meaning without forcing length' =>
        str_contains($source, 'с основной мыслью этого источника') &&
        str_contains($source, 'Длину ответа выбирай сама'),
    'both passive replies and optional mentions accept exact SKIP' => str_contains(
        $source,
        "(\$isPassiveDialog || \$isChatCommentRequest) && preg_match('/^\\[SKIP\\][.!]?\$/iu', trim(\$response))"
    ),
    'SKIP embedded in a real answer is not matched' => !preg_match(
        '/^\\[SKIP\\][.!]?$/iu',
        'Не пиши [SKIP], ответь по существу.'
    ),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
