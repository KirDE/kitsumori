<?php

require_once __DIR__ . '/../Modules/Module.php';
require_once __DIR__ . '/../Modules/HelpModule.php';

use kirde\KobametalBot\Modules\HelpModule;

$html = HelpModule::formatCommandRows(['/question', '/q']);
$expected = '<p>🔹 <code>/question</code></p><p>🔹 <code>/q</code></p>';

if ($html !== $expected) {
    fwrite(STDERR, "Commands were not rendered as separate copyable paragraphs.\n$html\n");
    exit(1);
}

if (str_contains($html, '</code> <code>')) {
    fwrite(STDERR, "Adjacent commands still share one paragraph.\n");
    exit(1);
}

echo "Help command copy tests passed.\n";
