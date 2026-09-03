<?php

$root = dirname(__DIR__);
$botSource = (string)file_get_contents($root . '/Bot.php');
$summarySource = (string)file_get_contents($root . '/Modules/SummaryModule.php');
$workerSource = (string)file_get_contents($root . '/cli_delete_messages.php');

$checks = [
    'summary uses standard transport' => str_contains($summarySource, "'standard_transport' => true"),
    'scheduler launches independent worker' => str_contains($botSource, 'cli_delete_messages.php'),
    'worker waits until deadline' => str_contains($workerSource, 'sleep($waitSeconds)'),
    'worker deletes through standard API' => str_contains($workerSource, "'/deleteMessage'"),
    'worker retries transient failures' => str_contains($workerSource, 'attempt <= 3'),
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        fwrite(STDERR, "Failed: {$label}\n");
        exit(1);
    }
}

require_once $root . '/Helpers/StringsHelper.php';
$telegramHtml = \kirde\KobametalBot\Helpers\StringsHelper::markdownToTelegramHtml(
    "## Topic\n\n- One\n- [Two](https://example.com)"
);
foreach (['<h2', '<ul', '<li', '<p>'] as $unsupportedTag) {
    if (str_contains($telegramHtml, $unsupportedTag)) {
        fwrite(STDERR, "Unsupported standard Telegram tag remained: {$unsupportedTag}\n");
        exit(1);
    }
}
if (!str_contains($telegramHtml, '<b>Topic</b>') ||
    !str_contains($telegramHtml, '• One') ||
    !str_contains($telegramHtml, '<a href="https://example.com">Two</a>')) {
    fwrite(STDERR, "Markdown was not preserved as supported Telegram HTML.\n");
    exit(1);
}

$command = escapeshellarg(PHP_BINARY) . ' ' .
    escapeshellarg($root . '/cli_delete_messages.php') . ' ' .
    escapeshellarg('/tmp/not-a-kobametal-job.json') . ' 2>&1';
exec($command, $output, $exitCode);
if ($exitCode !== 2 || !str_contains(implode("\n", $output), 'invalid_job=1')) {
    fwrite(STDERR, "Worker did not reject an invalid job safely.\n");
    exit(1);
}

echo "Message deletion regression tests passed.\n";
