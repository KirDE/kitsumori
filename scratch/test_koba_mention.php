<?php

require_once dirname(__DIR__) . '/ChatActions.php';

use kirde\KobametalBot\ChatActions;

$cases = [
    'коба' => true,
    'KOBA' => true,
    'Коба, альбом хоть выпусти' => true,
    'новый альбом Кобы' => true,
    'вопрос к Кобе' => true,
    'покажите это Кобу' => true,
    'спорить с Кобой' => true,
    'доволен Кобою' => true,
    'у Кобы опять планы' => true,
    'Ну что, koba?' => true,
    'otfgk' => true,
    'OTFGK, ответь' => true,
    '(otfgk)' => true,
    '(коба)' => true,
    'кобальт' => false,
    'якобас' => false,
    'kobayashi' => false,
    'notfgk' => false,
    'otfgking' => false,
    'otfgk_name' => false,
    'кобольд' => false,
    '' => false,
];

foreach ($cases as $text => $expected) {
    $actual = ChatActions::containsKobaMention($text);
    if ($actual !== $expected) {
        fwrite(STDERR, sprintf(
            "Failed for %s: expected %s, got %s\n",
            var_export($text, true),
            var_export($expected, true),
            var_export($actual, true)
        ));
        exit(1);
    }
}

echo "Koba mention tests passed.\n";
