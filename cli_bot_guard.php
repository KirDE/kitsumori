<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\Helpers\BotGuard;
use kirde\KobametalBot\Helpers\BotGuardApi;
use kirde\KobametalBot\Helpers\BotGuardRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/vendor/autoload.php';
$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
\kirde\KobametalBot\Helpers\PlatformGate::enter($config);
$prefix = (string)($config['dbPrefix'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
    throw new RuntimeException('Invalid database prefix');
}
$lock = fopen(\kirde\KobametalBot\Helpers\RuntimeConfig::path('data',__DIR__.'/data').'/bot-guard-worker-'.hash('sha256',\kirde\KobametalBot\Helpers\RuntimeConfig::botName($config)).'.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "already_running=1\n";
    exit;
}
try {
    $pdo = new PDO('mysql:host=localhost;port=' . (int)($config['dbPort'] ?? 3306)
        . ';dbname=ingress_missions;charset=utf8mb4', $config['dbUser'], $config['dbPass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $name = $config['storageBotName'] ?? ('@' . ltrim((string)$config['botName'], '@'));
    $repo = new BotGuardRepository($pdo, $prefix, $name);
    $api = new BotGuardApi(rtrim($config['botApiHost']??'http://127.0.0.1:8081','/').'/bot'.$config['botApiToken']);
    // Recovery for cleanup jobs whose detached 30-second runner was interrupted.
    \kirde\KobametalBot\Helpers\MessageCleanup::configured($config)->tick();
    $guard = new BotGuard($repo, $api, (int)explode(':', $config['botApiToken'], 2)[0],
        new \kirde\KobametalBot\Helpers\ChatSettingsRepository($pdo, $prefix, $name,
            \kirde\KobametalBot\Helpers\ChatSettings::superAdmins($config),$config),
        static function(int $chat,int $message,int $due)use($config):void{
            \kirde\KobametalBot\Helpers\MessageCleanup::configured($config)->schedule($chat,$message,$due);
            \kirde\KobametalBot\Helpers\MessageCleanup::wake();
        });
    $chats = $repo->chats();
    if (in_array('--discover', $argv, true)) {
        // Only recorded group IDs, never private conversations. No historical bot removal.
        $stmt = $pdo->prepare('SELECT DISTINCT chat_id FROM `' . $prefix . 'bot_messages` WHERE bot_name=? AND chat_id<0');
        $stmt->execute([$name]);
        $chats = array_unique(array_merge($chats, $config['discoveryChatIds']??[],
            array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }
    $failed = false;
    foreach ($chats as $chatId) {
        try {
            echo json_encode($guard->tick((int)$chatId), JSON_UNESCAPED_SLASHES) . PHP_EOL;
        } catch (Throwable $error) {
            fwrite(STDERR, 'bot_guard_chat_error=' . $error::class . PHP_EOL);
            $failed = true;
        }
    }
    $spamRepo=new \kirde\KobametalBot\Helpers\SpamRepository($pdo,$prefix,$name);
    $spam=new \kirde\KobametalBot\Helpers\AntiSpam($spamRepo,
        new \kirde\KobametalBot\Helpers\ChatSettingsRepository($pdo,$prefix,$name,
            \kirde\KobametalBot\Helpers\ChatSettings::superAdmins($config),$config),$api,
        (int)explode(':',$config['botApiToken'],2)[0],\kirde\KobametalBot\Helpers\ChatSettings::superAdmins($config),$name,
        static fn(string $event)=>fwrite(STDERR,$event.PHP_EOL),null,
        new \kirde\KobametalBot\Helpers\SemanticSpamMatcher((string)($config['chatGptApiKey']??'')),
        (string)($config['botUsername']??$config['botName']),new \kirde\KobametalBot\Helpers\ProfileSpamMatcher((string)($config['chatGptApiKey']??'')));
    $spamChats=$spamRepo->chats();
    foreach($spamChats as $chatId){
        try{$spam->tick($chatId);}
        catch(Throwable $error){fwrite(STDERR,'antispam_worker_error='.$error::class.PHP_EOL);$failed=true;}
    }
    echo 'guest_guard_worker_version=1'.PHP_EOL;
    echo 'antispam_worker_version=1 chats='.count($spamChats).PHP_EOL;
    echo 'worker_completed_at=' . gmdate('c') . PHP_EOL;
    exit($failed ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'bot_guard_worker_error=' . $error::class . PHP_EOL);
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
