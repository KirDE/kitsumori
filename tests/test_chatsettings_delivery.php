<?php
declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\AntiSpam;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\Module;
use Medoo\Medoo;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/vendor/autoload.php';

// Exercise the actual archive gate, command dispatcher and outbound payload builder.
final class DeliveryBot extends Bot
{
    public array $requests = [], $cleanups = [];
    public int $lookups = 0;

    private array $responses;

    public static function deliver(Medoo $db, array $update, array $responses = [], string $name = '@Fixture'): self
    {
        $bot = new self([
            'storageBotName' => $name, 'botName' => 'FixtureMenu', 'botApiToken' => 'fixture',
            'dbPrefix' => 'f_', 'superAdminIds' => [31],
            'profiles' => ['default' => ['modules' => ['chat_settings'], 'translations' => [],
                'legacy_commands' => false, 'legacy_reactions' => false, 'features' => []]],
        ], $db);
        $bot->responses = $responses;
        $bot->processUpdate(new IncomingMessage($bot->telegramUsername(), json_encode($update, JSON_THROW_ON_ERROR)));
        return $bot;
    }

    public function antiSpamService(): ?AntiSpam { return null; }
    public function register() {}
    public function getSettings($id) { return []; }
    public function getModule(string $name): ?Module { return $name === 'instagram' ? null : parent::getModule($name); }
    public function processPendingDeletions(): void {}
    public function log($text) {}
    public function checkMemberStatus($chatId, $userId, ?array &$user = null) { return $userId === 30 ? 'creator' : 'member'; }
    public function chatSettingsCapabilities(int $chatId): array
    {
        $this->lookups++;
        return ['can_restrict' => false, 'can_delete' => false];
    }
    public function scheduleMessageCleanup(int $chat, int $message, int $due): void { $this->cleanups[] = [$chat, $message]; }
    protected function send($url, $postString, $retries = 0)
    {
        if (basename($url) !== 'sendMessage') { throw new RuntimeException('Unexpected method'); }
        $this->requests[] = $postString;
        return array_shift($this->responses) ?? ['ok' => true, 'result' => ['message_id' => 0, 'ephemeral_message_id' => 90]];
    }
}

function verifyDelivery(bool $valid, string $reason): void
{
    if (!$valid) { throw new RuntimeException($reason); }
}

$db = new Medoo(['type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'f_']);
$db->pdo->exec('CREATE TABLE f_bot_state (bot_name TEXT, state TEXT, value TEXT, PRIMARY KEY(bot_name,state));
    CREATE TABLE f_bot_messages (bot_name TEXT, chat_id INTEGER, message_id INTEGER, user_id INTEGER, type TEXT,
        message TEXT, sender_tag TEXT, media_group_id TEXT, reply_to_message_id INTEGER, PRIMARY KEY(bot_name,chat_id,message_id));
    CREATE TABLE f_bot_chat_settings (bot_name TEXT, chat_id INTEGER, config_json TEXT, revision INTEGER DEFAULT 0,
        updated_by INTEGER, updated_at INTEGER, PRIMARY KEY(bot_name,chat_id));
    CREATE TABLE f_bot_chat_settings_audit (bot_name TEXT, chat_id INTEGER, revision INTEGER, setting_key TEXT,
        old_value TEXT, new_value TEXT, actor_id INTEGER, changed_at INTEGER)');
$message = ['message_id' => 0, 'ephemeral_message_id' => 71, 'from' => ['id' => 30, 'is_bot' => false],
    'chat' => ['id' => -45, 'type' => 'supergroup'], 'is_topic_message' => true, 'message_thread_id' => 7,
    'date' => time(), 'text' => '/chatsettings@FixtureMenu'];
$update = ['update_id' => 101, 'message' => $message];
$first = DeliveryBot::deliver($db, $update);
verifyDelivery(count($first->requests) === 1 && !$first->cleanups, 'First menu command');
verifyDelivery(!$db->has('bot_messages', ['message_id' => 0]), 'Private command stays out of shared history');
$db->pdo->exec("INSERT INTO f_bot_messages (bot_name,chat_id,message_id,message) VALUES ('@Fixture',-45,0,'legacy')");
$second = $update;
$second['update_id']++;
$second['message']['ephemeral_message_id']++;
$bot = DeliveryBot::deliver($db, $second);
$post = $bot->requests[0];
verifyDelivery(count($bot->requests) === 1 && isset($post['reply_markup']) && $post['chat_id'] === -45
    && $post['message_thread_id'] === 7 && !isset($post['reply_to_message_id'])
    && json_decode($post['reply_parameters'], true) === ['ephemeral_message_id' => 72]
    && json_decode($post['ephemeral_message_parameters'], true) === ['receiver_user_id' => 30], 'Second private panel');
verifyDelivery($bot->lookups === 1, 'Only one bot rights lookup per panel');
verifyDelivery(!(DeliveryBot::deliver($db, $update))->requests, 'Out-of-order redelivery suppressed');
verifyDelivery(count((DeliveryBot::deliver($db, $update, [], '@Other'))->requests) === 1, 'Independent bot scope');
verifyDelivery($db->get('bot_messages', 'message', ['message_id' => 0]) === 'legacy', 'Legacy row preserved');
$change = ['update_id' => 103, 'message' => array_replace($message, ['text' => '/chatsettings timezone Asia/Tokyo'])];
verifyDelivery(count((DeliveryBot::deliver($db, $change))->requests) === 1, 'Telegram may reuse an expired ephemeral ID');
verifyDelivery(!(DeliveryBot::deliver($db, $change))->requests && $db->count('bot_chat_settings_audit') === 1, 'No duplicate change');

$rejection = ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BOT_NOT_ADMIN'];
$ordinary = $message;
unset($ordinary['ephemeral_message_id']);
$ordinary['message_id'] = 50;
$bot = DeliveryBot::deliver($db, ['message' => $ordinary], [$rejection, ['ok' => false, 'error_code' => 403]]);
verifyDelivery(count($bot->requests) === 2 && !$bot->cleanups, 'Blocked DM stops delivery');
[$panel, $hint] = $bot->requests;
verifyDelivery($panel['chat_id'] === -45 && isset($panel['reply_markup'])
    && json_decode($panel['ephemeral_message_parameters'], true) === ['receiver_user_id' => 30]
    && json_decode($panel['reply_parameters'], true) === ['message_id' => 50], 'Ordinary command still tries private group delivery');
verifyDelivery($hint['chat_id'] === 30 && str_contains($hint['text'], '/chatsettings')
    && !str_contains($hint['text'], '-45') && !str_contains($hint['text'], 'Asia/Tokyo')
    && !array_diff(array_keys($hint), ['chat_id', 'text', 'parse_mode']), 'DM contains only a generic hint');
verifyDelivery($db->has('bot_messages', ['bot_name' => '@Fixture', 'chat_id' => -45, 'message_id' => 50]),
    'Ordinary command keeps its archive key');
$ordinary['message_id']++;
$bot = DeliveryBot::deliver($db, ['message' => $ordinary], [
    ['description' => 'BOT_NOT_ADMIN'] + $rejection, ['ok' => true, 'result' => ['message_id' => 88]],
]);
verifyDelivery(array_column($bot->requests, 'chat_id') === [-45, 30] && !$bot->cleanups,
    'Successful hint never schedules deletion in the group');
foreach ([['ok' => true], ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: other'],
    ['delivery_uncertain' => true] + $rejection, ['partial_delivery' => true] + $rejection,
    ['error_code' => 403] + $rejection] as $response) {
    $ordinary['message_id']++;
    verifyDelivery(count((DeliveryBot::deliver($db, ['message' => $ordinary], [$response]))->requests) === 1, 'No speculative DM');
}
$ordinary['message_id']++;
$ordinary['from']['id'] = 32;
$bot = DeliveryBot::deliver($db, ['message' => $ordinary], [$rejection]);
verifyDelivery(count($bot->requests) === 1 && !isset($bot->requests[0]['reply_markup']), 'No panel or DM after a denial');
$message['chat'] = ['id' => -46, 'type' => 'group'];
$bot = DeliveryBot::deliver($db, ['message' => $message], [$rejection]);
verifyDelivery(count($bot->requests) === 1 && isset($bot->requests[0]['reply_markup']), 'No DM for an ephemeral command');
verifyDelivery(!(DeliveryBot::deliver($db, ['message' => $message]))->requests, 'Deduplicate even without update_id');
$message['from']['id'] = 32;
$bot = DeliveryBot::deliver($db, ['message' => $message]);
verifyDelivery(count($bot->requests) === 1 && !isset($bot->requests[0]['reply_markup'])
    && json_decode($bot->requests[0]['ephemeral_message_parameters'], true) === ['receiver_user_id' => 32], 'Private denial');
foreach ([['sender_chat' => ['id' => -46]], ['ephemeral_message_id' => 0], ['ephemeral_message_id' => '97'],
    ['from' => ['id' => 31, 'is_bot' => true]], ['text' => '/chatsettings@Elsewhere']] as $invalid) {
    verifyDelivery(!(DeliveryBot::deliver($db, ['update_id' => 200, 'message' => array_replace($message, $invalid)]))->requests,
        'Invalid or foreign command ignored');
}
$message['from']['id'] = 31;
$message['text'] = '/chatsettings';
verifyDelivery(isset((DeliveryBot::deliver($db, ['message' => $message]))->requests[0]['reply_markup']), 'Configured superadmin');
unset($message['ephemeral_message_id']);
verifyDelivery(!(DeliveryBot::deliver($db, ['message' => $message]))->requests, 'Zero alone is not a private command');
echo "chatsettings_delivery passed\n";
