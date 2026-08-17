<?php

$source = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');

$assertions = [
    'direct replies are explicitly always continued' => str_contains(
        $source,
        'Всегда продолжай этот диалог'
    ),
    'direct replies explicitly forbid SKIP' => str_contains(
        $source,
        'Не отвечай [SKIP]'
    ),
    'SKIP guard is limited to optional chat comments' => str_contains(
        $source,
        "if (\$isChatCommentRequest && str_contains(trim(\$response), '[SKIP]'))"
    ),
    'old passive-dialog SKIP guard is gone' => !str_contains(
        $source,
        "(\$isPassiveDialog || \$isChatCommentRequest) && str_contains"
    ),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
