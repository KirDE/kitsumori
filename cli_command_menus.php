<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{CommandMenus, CommandMenuContext, PlatformDatabase, RuntimeConfig};
use kirde\KobametalBot\TelegramApiClient;
use Medoo\Medoo;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/vendor/autoload.php';

if ($argc !== 2 || !in_array($argv[1], ['--preview','--apply'], true)) {
    fwrite(STDERR, "Usage: php cli_command_menus.php --preview|--apply\n");
    exit(2);
}

try {
    $config = RuntimeConfig::load();
    $managed = $config['commandMenus'] ?? [];
    if (!is_array($managed) || !array_is_list($managed)) throw new InvalidArgumentException();
    $api = new TelegramApiClient($config);
    $db = new Medoo(['type'=>'mysql', 'pdo'=>PlatformDatabase::connect($config), 'prefix'=>$config['dbPrefix']]);
    $render = static function (array $scope, string $language) use ($config, $db, $api): array {
        return (new CommandMenuContext($config, $db, $api, $scope, $language))->render($scope['type']);
    };
    $apply = $argv[1] === '--apply';
    $results = CommandMenus::sync($managed, $api, $render, $apply);
    foreach ($results as $offset => $entry) {
        echo json_encode([
            'index'=>$offset, 'scope'=>$entry['target']['scope']['type'], 'language'=>$entry['target']['language_code'],
            'action'=>$entry['method'] ?? 'unchanged', 'previous'=>array_column($entry['current'], 'command'),
            'desired'=>$entry['commands'], 'applied'=>$apply && $entry['method'] !== null,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }
    echo 'managed_menus='.count($results).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "command_menus=failed\n");
    exit(1);
}
