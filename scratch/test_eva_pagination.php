<?php

require_once dirname(__DIR__) . '/Modules/Module.php';
require_once dirname(__DIR__) . '/Modules/EvaModule.php';

use kirde\KobametalBot\Modules\EvaModule;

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
