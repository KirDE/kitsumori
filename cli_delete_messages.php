<?php

declare(strict_types=1);

$jobDir = sys_get_temp_dir() . '/kobametal_delete_jobs';
$jobPath = $argv[1] ?? '';
if (
    $jobPath === '' ||
    dirname($jobPath) !== $jobDir ||
    !preg_match('/^delete_[a-f0-9]{32}\.json$/D', basename($jobPath)) ||
    !is_file($jobPath)
) {
    fwrite(STDERR, "invalid_job=1\n");
    exit(2);
}

$job = json_decode((string)file_get_contents($jobPath), true);
if (
    !is_array($job) ||
    !isset($job['chat_id'], $job['message_ids'], $job['delete_after']) ||
    !is_array($job['message_ids'])
) {
    fwrite(STDERR, "invalid_job_data=1\n");
    exit(2);
}

$waitSeconds = max(0, (int)$job['delete_after'] - time());
if ($waitSeconds > 0) {
    sleep($waitSeconds);
}

$config = include __DIR__ . '/config.php';
$token = (string)($config['botApiToken'] ?? '');
if ($token === '') {
    fwrite(STDERR, "missing_bot_token=1\n");
    exit(2);
}
$host = rtrim((string)($config['botApiHost'] ?? 'http://127.0.0.1:8081'), '/');
$url = $host . '/bot' . $token . '/deleteMessage';
$failed = [];

foreach (array_unique(array_map('intval', $job['message_ids'])) as $messageId) {
    if ($messageId <= 0) {
        continue;
    }

    $deleted = false;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'chat_id' => (string)$job['chat_id'],
                'message_id' => $messageId,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($curl);
        $decoded = is_string($response) ? json_decode($response, true) : null;
        curl_close($curl);

        if (!empty($decoded['ok'])) {
            $deleted = true;
            break;
        }

        // Telegram returns 400 if another worker or moderator already removed it.
        if ((int)($decoded['error_code'] ?? 0) === 400) {
            $deleted = true;
            break;
        }

        if ($attempt < 3) {
            sleep(2 ** $attempt);
        }
    }

    if (!$deleted) {
        $failed[] = $messageId;
    }
}

if ($failed === []) {
    unlink($jobPath);
    exit(0);
}

$job['message_ids'] = $failed;
$job['delete_after'] = time();
file_put_contents(
    $jobPath,
    json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    LOCK_EX
);
fwrite(STDERR, 'delete_failed=' . implode(',', $failed) . PHP_EOL);
exit(1);
