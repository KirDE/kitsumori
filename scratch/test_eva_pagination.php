<?php

require_once dirname(__DIR__) . '/Modules/Module.php';
require_once dirname(__DIR__) . '/Eva.php';
require_once dirname(__DIR__) . '/Modules/EvaModule.php';

use kirde\KobametalBot\Eva;
use kirde\KobametalBot\Modules\EvaModule;

if (Eva::normalizeDailyTitle('') !== Eva::DEFAULT_DAILY_TITLE) {
    fwrite(STDERR, "Empty daily title did not fall back to the default.\n");
    exit(1);
}

if (Eva::normalizeDailyTitle('  Тёмик дня  ') !== 'Тёмик дня') {
    fwrite(STDERR, "Dynamic daily title was not normalized.\n");
    exit(1);
}

$currentState = json_encode([
    'user_id' => 123,
    'timestamp' => time(),
    'title' => 'Хуева дня',
], JSON_UNESCAPED_UNICODE);
if (Eva::dailyTitleFromCurrentState($currentState) !== 'Хуева дня') {
    fwrite(STDERR, "Current dynamic daily title was not restored.\n");
    exit(1);
}

if (Eva::dailyTitleFromCurrentState('{"user_id":123,"timestamp":1}') !== Eva::DEFAULT_DAILY_TITLE) {
    fwrite(STDERR, "Legacy current Eva state is not compatible.\n");
    exit(1);
}

$cases = [
    [0, 1, []],
    [0, 3, ['eva_top_noop', 'eva_top|1']],
    [1, 3, ['eva_top|0', 'eva_top_noop', 'eva_top|2']],
    [2, 3, ['eva_top|1', 'eva_top_noop']],
];

foreach ($cases as [$page, $count, $expectedCallbacks]) {
    $keyboard = json_decode(EvaModule::buildTopEvaKeyboard($page, $count), true);
    $buttons = $keyboard['inline_keyboard'][0] ?? [];
    $actualCallbacks = array_column($buttons, 'callback_data');
    if ($actualCallbacks !== $expectedCallbacks) {
        fwrite(STDERR, "Unexpected keyboard for page $page/$count\n");
        exit(1);
    }
}

echo "Eva pagination tests passed.\n";
