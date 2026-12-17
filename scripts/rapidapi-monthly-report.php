<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$path = $argv[1] ?? '';
if ($argc !== 2 || !preg_match('/^instaLog_(\d{4}-(?:0[1-9]|1[0-2]))\.txt$/D', basename($path), $match)) {
    fwrite(STDERR, "Usage: php scripts/rapidapi-monthly-report.php /path/to/instaLog_YYYY-MM.txt\n");
    exit(2);
}
$handle = @fopen($path, 'r');
if ($handle === false) {
    fwrite(STDERR, "Unable to open the downloader log.\n");
    exit(1);
}

$month = $match[1];
$keys = [];
while (($line = fgets($handle)) !== false) {
    if (!str_starts_with($line, $month.'-') || ($line[19] ?? '') !== ';' || ($line[20] ?? '') !== '{') {
        continue;
    }
    $attempt = json_decode(substr($line, 20), true);
    $key = $attempt['key_id'] ?? null;
    $startedAt = $attempt['started_at'] ?? null;
    if (($attempt['event'] ?? null) !== 'rapidapi_metadata_attempt'
        || !is_bool($attempt['success'] ?? null)
        || !is_string($startedAt) || !str_starts_with($startedAt, $month.'-')
        || !is_string($key) || !preg_match('/^[0-9a-f]{64}$/D', $key)) {
        continue;
    }
    $keys[$key] ??= [
        'key_id' => $key,
        'requests' => 0,
        'successes' => 0,
        'failures' => 0,
        'first_monthly_quota_rejection_at' => null,
    ];
    $keys[$key]['requests']++;
    $keys[$key][$attempt['success'] ? 'successes' : 'failures']++;
    $first = $keys[$key]['first_monthly_quota_rejection_at'];
    $observedAt = $attempt['observed_at'] ?? null;
    if (!$attempt['success'] && ($attempt['limit'] ?? null) === 'monthly_quota'
        && is_string($observedAt) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $observedAt)
        && ($first === null || $observedAt < $first)) {
        $keys[$key]['first_monthly_quota_rejection_at'] = $observedAt;
    }
}
$readComplete = feof($handle);
fclose($handle);
if (!$readComplete) {
    fwrite(STDERR, "Unable to read the complete downloader log.\n");
    exit(1);
}

ksort($keys);
echo json_encode(['month_utc' => $month, 'keys' => array_values($keys)], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
