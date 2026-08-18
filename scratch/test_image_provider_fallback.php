<?php

declare(strict_types=1);

$imageSource = file_get_contents(__DIR__ . '/../Modules/ImageModule.php');
$editSource = file_get_contents(__DIR__ . '/../Modules/ImageEditModule.php');
$chain = '[AiModule::GEMINI, AiModule::CHATGPT, AiModule::QWEN]';

$assertions = [
    '/i has Gemini-ChatGPT-Qwen fallback order' => str_contains($imageSource, $chain),
    '/ie has Gemini-ChatGPT-Qwen fallback order' => str_contains($editSource, $chain),
    '/i explicit provider remains a single-provider list' => str_contains($imageSource, '? [$forcedProvider]'),
    '/ie explicit provider remains a single-provider list' => str_contains($editSource, '? [$forcedProvider]'),
    '/i records the successful provider' => str_contains($imageSource, 'time() . \'_\' . $usedProvider'),
    '/ie records the successful provider' => str_contains($editSource, 'time() . \'_edit_\' . $usedProvider'),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
