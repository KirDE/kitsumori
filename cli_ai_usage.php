<?php
declare(strict_types=1);

use kirde\KobametalBot\Helpers\{AiUsageLedger, PlatformConfig, PlatformDatabase, PlatformDeployment, PlatformGate, RuntimeConfig};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';

$usage = "Usage: php cli_ai_usage.php [--chat-id=ID] [--from=YYYY-MM-DD] [--until=YYYY-MM-DD]\n";
if ($argc === 2 && $argv[1] === '--help') {
    echo $usage."UTC dates, exclusive --until. Set BOT_ID to select one registered bot.\n";
    exit;
}

try {
    // Unknown or repeated options must never silently broaden the requested scope.
    $options = [];
    for ($i = 1; $i < $argc; ++$i) {
        [$option, $value] = array_pad(explode('=', $argv[$i], 2), 2, null);
        if (!in_array($option, ['--chat-id', '--from', '--until'], true) || isset($options[$option])) {
            throw new InvalidArgumentException();
        }
        $value ??= $argv[++$i] ?? '';
        if ($value === '') { throw new InvalidArgumentException(); }
        $options[$option] = $value;
    }
    $chatId = null;
    if (isset($options['--chat-id'])) {
        $chatId = (int)$options['--chat-id'];
        if ($chatId === 0 || (string)$chatId !== $options['--chat-id']) { throw new InvalidArgumentException(); }
    }
    $utc = new DateTimeZone('UTC');
    $day = static function (string $value) use ($utc): DateTimeImmutable {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc);
        if (!$date || $date->format('Y-m-d') !== $value || $date->getTimestamp() < 0) {
            throw new InvalidArgumentException();
        }
        return $date;
    };
    $until = isset($options['--until']) ? $day($options['--until']) : null;
    $from = isset($options['--from']) ? $day($options['--from'])
        : ($until?->modify('-1 day') ?? new DateTimeImmutable('today', $utc));
    $until ??= $from->modify('+1 day');
    if ($from->getTimestamp() < 0 || $from >= $until) { throw new InvalidArgumentException(); }
} catch (InvalidArgumentException) {
    fwrite(STDERR, $usage);
    exit(2);
}

try {
    $platform = PlatformDeployment::read();
    $selected = getenv('BOT_ID');
    if ($platform['version'] !== 2 || ($selected !== false && !isset($platform['bots'][$selected]))) {
        throw new RuntimeException();
    }
    PlatformGate::enter($platform['shared']);
    $db = PlatformDatabase::connect($platform['shared']);
    $rows = [];
    foreach ($selected === false ? array_keys($platform['bots']) : [$selected] as $id) {
        $config = PlatformConfig::forBot($platform, (string)$id);
        $ledger = new AiUsageLedger($db, $config['dbPrefix'], RuntimeConfig::botName($config));
        foreach ($ledger->report($from->getTimestamp(), $until->getTimestamp(), $chatId) as $row) {
            $rows[] = ['bot_id'=>(string)$id] + $row;
        }
    }
    echo json_encode([
        'timezone'=>'UTC', 'from'=>$from->format('Y-m-d'), 'until'=>$until->format('Y-m-d'),
        'bot_id'=>$selected === false ? null : $selected, 'chat_id'=>$chatId, 'rows'=>$rows,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "ai_usage_report=failed\n");
    exit(1);
}
