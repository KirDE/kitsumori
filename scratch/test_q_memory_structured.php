<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/AiMemory.php';

use kirde\KobametalBot\Helpers\AiMemory;

$schema = AiMemory::responseSchema();
if (($schema['additionalProperties'] ?? null) !== false
    || ($schema['properties']['memory_action']['enum'] ?? []) !== ['none', 'replace', 'delete']) {
    fwrite(STDERR, "FAIL: strict response schema\n");
    exit(1);
}

$replace = AiMemory::normalizeResponse([
    'reply' => 'Запомнила.',
    'memory_action' => 'replace',
    'memory' => "Любит красный цвет.\n",
]);
if ($replace !== [
    'reply' => 'Запомнила.',
    'memory_action' => 'replace',
    'memory' => 'Любит красный цвет.',
]) {
    fwrite(STDERR, "FAIL: replace normalization\n");
    exit(1);
}

$delete = AiMemory::normalizeResponse([
    'reply' => 'Забыла.',
    'memory_action' => 'delete',
    'memory' => 'must be discarded',
]);
if ($delete['memory_action'] !== 'delete' || $delete['memory'] !== '') {
    fwrite(STDERR, "FAIL: delete normalization\n");
    exit(1);
}

$invalid = AiMemory::normalizeResponse([
    'reply' => 'Обычный ответ.',
    'memory_action' => 'append',
    'memory' => 'must not be stored',
]);
if ($invalid['memory_action'] !== 'none' || $invalid['memory'] !== '') {
    fwrite(STDERR, "FAIL: invalid action is ignored\n");
    exit(1);
}

$questionSource = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');
$assertions = [
    'main q response uses strict memory schema' => str_contains($questionSource, 'AiMemory::responseSchema()'),
    'media q response uses structured output' => str_contains($questionSource, 'uploadMediaStructured('),
    'memory decision is applied immediately' => str_contains($questionSource, 'applyMemoryDecision($chatId, $userId, $memoryDecision)'),
    'conversation compaction no longer writes user memories' => !str_contains($questionSource, "['user_memories']"),
    'stored memory is separated from current message' => str_contains($questionSource, 'context only; not a statement from the current message'),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
}

echo "PASS: structured immediate q memory\n";
