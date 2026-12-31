<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatWrapped};
use kirde\KobametalBot\Helpers\{ChatWrappedEditor, PlatformDeployment, RuntimeConfig, SharedPlatform};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';

ini_set('display_errors', '0');
ini_set('log_errors', '0');
try {
    $args = array_slice($argv, 1);
    $scheduled = $args === ['--scheduled'];
    $options = ChatWrapped::options($scheduled ? ['--send-all'] : $args);
    $botId = getenv('BOT_ID');
    if ($botId === false || $botId === '') { throw new InvalidArgumentException(); }
} catch (InvalidArgumentException) {
    fwrite(STDERR, "Usage: BOT_ID=... php cli_chat_wrapped.php [--year=YYYY] [--chat=-ID] [--exclude=KEY,...] [--dry-run|--preview|--preview-full|--preview-ai|--send|--send-all]\n");
    exit(2);
}

$publish = in_array($options['mode'], ['send', 'send-all'], true);
$failed = false;
try {
    if ($scheduled && !ChatWrapped::scheduled(PlatformDeployment::read(), $botId)) {
        echo "chat_wrapped=inactive\n";
        exit;
    }
    $config = RuntimeConfig::load();
    $year = $options['year'] ?? ((int)date('Y') - 1);
    $bot = new Bot($config);
    $bot->db = $bot->initDatabase();
    $directory = $options['mode'] === 'dry-run' ? '' : RuntimeConfig::sharedPath('temp', $config);
    $wrapped = new ChatWrapped($bot, $directory, $config['chatWrappedTopics'] ?? [], new ChatWrappedEditor($config), $options['exclude'] ?? []);
    foreach ($wrapped->run($year, $options['chat'], $options['mode']) as $chat => $result) {
        if (in_array($result['status'], ['failed', 'uncertain'], true)) { $failed = true; }
        echo json_encode(['chat'=>$chat, 'year'=>$year] + $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'chat_wrapped_failed='.$error::class.PHP_EOL);
    $failed = true;
}
exit($failed ? ($publish ? SharedPlatform::EXIT_UNSAFE_TO_RETRY : 1) : 0);
