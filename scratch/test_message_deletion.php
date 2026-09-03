<?php

$root = dirname(__DIR__);
$botSource = (string)file_get_contents($root . '/Bot.php');
$summarySource = (string)file_get_contents($root . '/Modules/SummaryModule.php');
$workerSource = (string)file_get_contents($root . '/cli_delete_messages.php');

$checks = [
    'summary keeps rich transport' => str_contains($summarySource, "'uncollapsed_rich' => true"),
    'ephemeral rich bypasses expandable details' => str_contains($botSource, "if (!empty(\$param['uncollapsed_rich']))"),
    'summary does not use standard transport' => !str_contains($summarySource, "'standard_transport' => true"),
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

$command = escapeshellarg(PHP_BINARY) . ' ' .
    escapeshellarg($root . '/cli_delete_messages.php') . ' ' .
    escapeshellarg('/tmp/not-a-kobametal-job.json') . ' 2>&1';
exec($command, $output, $exitCode);
if ($exitCode !== 2 || !str_contains(implode("\n", $output), 'invalid_job=1')) {
    fwrite(STDERR, "Worker did not reject an invalid job safely.\n");
    exit(1);
}

echo "Message deletion regression tests passed.\n";
