<?php

require_once __DIR__ . '/../ChatActions.php';

use kirde\KobametalBot\ChatActions;

$source = file_get_contents(__DIR__ . '/../ChatActions.php');
if (!preg_match('/\$pattern\s*=\s*(\x27(?:[^\x27\\\\]|\\\\.)*\x27);/', $source, $literal)) {
    fwrite(STDERR, "Could not load profanity pattern\n");
    exit(1);
}
eval('$pattern = ' . $literal[1] . ';');

$cases = [
    'masked news quote is allowed' => [
        "«Нах*й с*ка бл*ть, пид*расы еб*ные»\n\nНа англоязычной трансляции The International включили звук из кабинок Team Spirit сразу после победы.\n\nФатальная ошибка.\n\n👉 Топор +18. Подписаться",
        false,
    ],
    'multiple internal asterisks are allowed' => ['п*д***расы', false],
    'plain profanity is detected' => ['Это полный пиздец', true],
    'plain profanity alongside masked profanity is detected' => ['бл*ть, но это пиздец', true],
    'ordinary text is allowed' => ['Фатальная ошибка в трансляции', false],
];

foreach ($cases as $name => [$message, $expected]) {
    $actual = preg_match($pattern, ChatActions::prepareProfanityCheck($message)) === 1;
    if ($actual !== $expected) {
        fwrite(STDERR, "$name: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
        exit(1);
    }
}

echo "Profanity filter tests passed\n";
