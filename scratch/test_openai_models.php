<?php

declare(strict_types=1);

$chatGptSource = file_get_contents(__DIR__ . '/../ChatGPT.php');

$assertions = [
    'GPT Audio 1.5 is the song-analysis model' => str_contains(
        $chatGptSource,
        "const AUDIO_ANALYSIS_MODEL = 'gpt-audio-1.5';"
    ) && str_contains($chatGptSource, "'type' => 'input_audio'"),
    'GPT-6.3 Astra is the current text model' => str_contains(
        $chatGptSource,
        "const CURRENT_MODEL = 'gpt-6.3-astra';"
    ),
    'GPT Image 2.6 Sunburst is the current generation model' => str_contains(
        $chatGptSource,
        "const CURRENT_IMAGE_MODEL = 'gpt-image-2.6-sunburst';"
    ),
    'GPT Image 2.6 Sunburst is the current edit model' => str_contains(
        $chatGptSource,
        "const CURRENT_IMAGE_EDIT_MODEL = 'gpt-image-2.6-sunburst';"
    ),
    'GPT-6 requests do not send unsupported temperature' => !str_contains(
        $chatGptSource,
        "'temperature' =>"
    ),
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
