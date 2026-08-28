<?php

declare(strict_types=1);

$questionSource = file_get_contents(__DIR__ . '/../Modules/QuestionModule.php');
$chatGptSource = file_get_contents(__DIR__ . '/../ChatGPT.php');
$geminiSource = file_get_contents(__DIR__ . '/../Gemini.php');
$qwenSource = file_get_contents(__DIR__ . '/../QwenAI.php');

$assertions = [
    'explicit /q fallback order is Gemini then Qwen' => str_contains(
        $questionSource,
        "foreach (['gemini', 'qwen'] as \$fallbackProvider)"
    ),
    'media bytes are reused by fallback providers' => str_contains(
        $questionSource,
        '? ($aiModule?->uploadMedia($mediaBytes, $mediaMimeType, $mediaFileName, $query, $fixed, $fallbackProvider) ?? \'\')'
    ),
    'Gemini uses the current pro preview model' => str_contains(
        $geminiSource,
        "public const CURRENT_MODEL = 'gemini-3.1-pro-preview';"
    ),
    'OpenAI vision output limit is not 1024' =>
        str_contains($chatGptSource, '"max_output_tokens" => self::MAX_OUTPUT_TOKENS') &&
        !str_contains($chatGptSource, '"max_output_tokens" => 1024'),
    'Gemini vision output limit is not 1024' =>
        str_contains($geminiSource, "'maxOutputTokens' => self::MAX_OUTPUT_TOKENS") &&
        !str_contains($geminiSource, "'maxOutputTokens' => 1024"),
    'Qwen vision output limit is not 1024' =>
        str_contains($qwenSource, "'max_tokens' => self::MAX_OUTPUT_TOKENS") &&
        !str_contains($qwenSource, "'max_tokens' => 1024"),
    'Gemini provider errors allow the next fallback' => str_contains(
        $geminiSource,
        "return 'API Error: ' . \$error;"
    ),
    'Qwen provider errors remain recognizable' => str_contains(
        $qwenSource,
        "return 'API Error: ' . self::errorMessage(\$response);"
    ),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
