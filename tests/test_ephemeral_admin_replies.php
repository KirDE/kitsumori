<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\AntiSpam;
use kirde\KobametalBot\{Bot, IncomingMessage};
use kirde\KobametalBot\Modules\{ChatSettingsModule, ImageEditModule, SettingsModule, SpamModule};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Reuse the synthetic SQLite fixtures, role checks and Telegram double.
require dirname(__DIR__) . '/scratch/test_antispam.php';
$originalChecks = $checks;

final class EphemeralPanelBot extends SpamPanelBot
{
    public array $requests = [], $cleanups = [], $permissions = [];
    public bool $fail = false, $rejectRich = false, $ordinary = false, $loadError = false;

    public function __construct(PDO $pdo)
    {
        parent::__construct($pdo);
        $this->db = new class($pdo) {
            public function __construct(public PDO $pdo) {}
            public function log(): array { return []; }
            public function select(...$args): array { return array_fill(0, 600, 'fixture_user'); }
        };
        $this->messageId = 100;
        (new ReflectionProperty(Bot::class, 'modules'))->setValue($this, [
            new SettingsModule($this), new ChatSettingsModule($this), new ImageEditModule($this),
        ]);
    }

    public function getUserId($username) { return 20; }
    public function confirmedUserId(string $username): int|false { return 20; }
    public function getSettings($id) { return $this->permissions[$id] ?? []; }
    public function updateSettings($id, $settings) { return $this->permissions[$id] = $settings; }
    public function chatSettingsCapabilities(int $chatId): array
    {
        if ($this->loadError) { throw new RuntimeException('fixture'); }
        return ['can_restrict' => true, 'can_delete' => true];
    }

    protected function send($url, $postString, $retries = 0)
    {
        $this->requests[] = [basename($url), $postString];
        if ($this->rejectRich && str_ends_with($url, '/sendRichMessage')) {
            return ['ok' => false, 'error_code' => 400];
        }
        if ($this->fail) { return ['ok' => false, 'error_code' => 403]; }
        if (str_ends_with($url, '/editEphemeralMessageText')) { return ['ok' => true, 'result' => true]; }
        $ephemeral = !$this->ordinary && isset($postString['ephemeral_message_parameters']);
        return ['ok' => true, 'result' => $ephemeral
            ? ['message_id' => 0, 'ephemeral_message_id' => 51] : ['message_id' => 40]];
    }

    public function scheduleMessageCleanup(int $chat, int $message, int $due): void
    {
        $this->cleanups[] = [$chat, $message, $due];
    }

    public function runCommand(array $command): array
    {
        $this->requests = $this->cleanups = [];
        $this->userId = $command['from']['id'];
        $this->incomingMessage = new IncomingMessage('fixture', json_encode(['message' => $command], JSON_THROW_ON_ERROR));
        (new ReflectionMethod(Bot::class, 'dispatchToModules'))->invoke($this, $command['text']);
        return $this->requests;
    }
}

function onlyInitiator(array $requests, int $actor): void
{
    spCheck(count($requests) > 0, 'expected a group reply');
    foreach ($requests as [$method, $post]) {
        spCheck(in_array($method, ['sendMessage', 'sendRichMessage'], true) && $post['chat_id'] === SP_CHAT
            && json_decode($post['ephemeral_message_parameters'] ?? 'null', true) === ['receiver_user_id' => $actor]
            && !isset($post['receiver_user_id']), "$method addresses only the initiating user in the current group");
    }
}

$bot = new EphemeralPanelBot(spDatabase());
$command = msg(100, '/settings', 800);
unset($command['chat']['type']);
onlyInitiator($bot->runCommand($command), 800);
$bot->runCommand(msg(100, '/iec', 800));
spCheck(count($bot->requests) === 1 && !isset($bot->requests[0][1]['ephemeral_message_parameters']),
    'other group commands keep ordinary delivery');
$command['chat']['type'] = 'group';
foreach (['/settings_allow_c_fixture', '/settings_deny_c_fixture'] as $text) {
    $command['text'] = $text;
    onlyInitiator($bot->runCommand($command), 800);
    spCheck(count($bot->requests) === 2, 'permission notice and follow-up query');
    spCheck(array_column($bot->cleanups, 1) === [100] && abs($bot->cleanups[0][2] - time() - 15) <= 1,
        'only the persistent group command expires after 15 seconds');
}
onlyInitiator($bot->runCommand(msg(100, '/settings_query_permissions', 800)), 800);
$bot->rejectRich = true;
onlyInitiator($bot->runCommand(msg(100, '/settings_query_user', 800)), 800);
$methods = array_column($bot->requests, 0);
spCheck(in_array('sendRichMessage', $methods, true) && count(array_keys($methods, 'sendMessage')) > 1,
    'every part of the rich-to-plain fallback was checked');
$bot->rejectRich = false;
$bot->fail = true;
onlyInitiator($bot->runCommand(msg(100, '/settings_query_user', 800)), 800);
spCheck(count($bot->requests) === 1, 'a forbidden send stops before fallback or further chunks');
$bot->fail = false;
spCheck(!$bot->runCommand(msg(100, '/settings_allow_c', 800, SP_CHAT - 1)) && !isset($bot->permissions[SP_CHAT]),
    'foreign settings command cannot change permissions or send a panel');
$bot->chatId = 800;
$private = msg(100, '/settings_allow_c', 800, 800);
$private['chat']['type'] = 'private';
$bot->runCommand($private);
spCheck(!isset($bot->requests[0][1]['ephemeral_message_parameters']) && array_column($bot->cleanups, 1) === [40, 100],
    'private settings keep ordinary delivery and cleanup');
$private['text'] = '/chatsettings';
$bot->runCommand($private);
spCheck(isset($bot->requests[0][1]['reply_markup']) && !isset($bot->requests[0][1]['ephemeral_message_parameters'])
    && array_column($bot->cleanups, 1) === [40], 'private settings panel keeps its cleanup');
$bot->chatId = 10;
$private['chat']['id'] = $private['from']['id'] = 10;
$bot->runCommand($private);
spCheck($bot->requests[0][1]['text'] === $bot->t('settings.access_denied') && !isset($bot->requests[0][1]['ephemeral_message_parameters'])
    && $bot->cleanups[0][0] === 10 && abs($bot->cleanups[0][2] - time() - 120) <= 1, 'private denial still expires in two minutes');

$bot->chatId = SP_CHAT;
$command = msg(100, '/chatsettings', 10) + ['is_topic_message' => true, 'message_thread_id' => 62];
onlyInitiator($bot->runCommand($command), 10);
spCheck(!$bot->cleanups && !isset($bot->requests[0][1]['reply_markup']), 'denial has no keyboard or persistent ID');
$bot->roles[SP_CHAT.':10'] = 'administrator';
$foreign = $command;
$foreign['chat']['id'] = SP_CHAT - 1;
$foreign['ephemeral_message_id'] = 53;
$bot->ordinary = true;
onlyInitiator($bot->runCommand($foreign), 10);
$post = $bot->requests[0][1];
spCheck(count($bot->requests) === 1 && $post['text'] === $bot->t('settings.access_denied')
    && !array_intersect(['reply_markup', 'reply_to_message_id', 'reply_parameters', 'message_thread_id'], array_keys($post)),
    'only an unanchored denial in the current group may answer a mismatched command');
spCheck(count($bot->cleanups) === 1 && $bot->cleanups[0][0] === SP_CHAT && $bot->cleanups[0][1] === 40
    && abs($bot->cleanups[0][2] - time() - 120) <= 1, 'positive denial ID expires only in the current chat');
$bot->ordinary = false;
$bot->fail = true;
onlyInitiator($bot->runCommand($foreign), 10);
spCheck(count($bot->requests) === 1 && !$bot->cleanups, 'failed private denial never produces a public retry');
$bot->fail = false;
spCheck(!$bot->runCommand($command + ['sender_chat' => ['id' => SP_CHAT]]), 'no reply to a synthetic anonymous sender');
$bot->loadError = true;
onlyInitiator($bot->runCommand($command), 10);
spCheck($bot->requests[0][1]['text'] === $bot->t('settings.load_failed'), 'panel loading error is private');
$bot->loadError = false;
onlyInitiator($bot->runCommand($command), 10);
$post = $bot->requests[0][1];
spCheck(!$bot->cleanups && isset($post['reply_markup']) && $post['message_thread_id'] === 62
    && json_decode($post['reply_parameters'], true) === ['message_id' => 100], 'panel preserves its topic and reply anchor');

$panel = new ChatSettingsModule($bot);
$toggle = 'cs|'.SP_CHAT.'|0|media_youtube|0';
$cb = panelCallback($toggle);
$cb['message'] = array_replace($cb['message'], ['message_id' => 0, 'ephemeral_message_id' => 51, 'receiver_user' => ['id' => 10]]);
$bot->requests = [];
foreach ([['ephemeral_message_id' => 0], ['message_id' => 51], ['receiver_user' => ['id' => 800]]] as $bad) {
    $invalid = $cb;
    $invalid['message'] = array_replace($cb['message'], $bad);
    $panel->handleCallback($toggle, $invalid);
    spCheck(end($bot->answers)[2] && !$bot->requests && $bot->chatFeatureEnabled('media_youtube'),
        'invalid or mismatched ephemeral address rejected before mutation');
}
$panel->handleCallback($toggle, $cb);
spCheck(!$bot->chatFeatureEnabled('media_youtube') && count($bot->requests) === 1, 'ephemeral panel changes setting');
$panel->handleCallback($toggle, $cb);
spCheck(count($bot->requests) === 2 && end($bot->answers)[1] === $bot->t('settings.stale'), 'stale button refreshes the panel');
unset($cb['message']['receiver_user']);
$panel->handleCallback('cs|'.SP_CHAT.'|1|language|0', $cb);
spCheck(count($bot->requests) === 3, 'callback sender receives language panel when receiver is omitted');
$bot->roles[SP_CHAT.':10'] = 'member';
$panel->handleCallback('cs|'.SP_CHAT.'|1|media_youtube|1', $cb);
spCheck(count($bot->requests) === 3 && !$bot->chatFeatureEnabled('media_youtube'), 'role rechecked before a change');

function checkPanelEdits(EphemeralPanelBot $bot): void
{
    spCheck(!$bot->edits, 'no ordinary edit');
    foreach ($bot->requests as [$method, $post]) {
        spCheck($method === 'editEphemeralMessageText' && $post['chat_id'] === SP_CHAT && $post['receiver_user_id'] === 10
            && $post['ephemeral_message_id'] === 51 && !isset($post['message_id']) && isset($post['reply_markup']),
            'edit keeps the original ephemeral panel and keyboard');
    }
}
checkPanelEdits($bot);

[$db, $rules, $settings, $api] = fixture();
$cleanups = [];
$cleanup = function ($chat, $id, $due) use (&$cleanups, &$api) {
    $cleanups[] = [$chat, $id, $due, count($api->calls('sendMessage'))];
};
$guard = new AntiSpam($rules, $settings, $api, 99, [800], '@SpamTest', null, $cleanup);
$api->responses['sendMessage:0'] = [['ok' => true, 'result' => ['message_id' => 0, 'ephemeral_message_id' => 9001]]];
$guard->handle(command(100, 800), 1000, false, SP_TIME);
onlyInitiator($api->calls('sendMessage'), 800);
spCheck(json_decode($api->calls('sendMessage')[0][1]['reply_parameters'], true) === ['message_id' => 100]
    && $cleanups === [[SP_CHAT, 100, SP_TIME, 1]], 'successful ban cleans up only the source after an ephemeral confirmation');
$guard->handle(command(100, 800), 1000, false, SP_TIME + 1);
spCheck(count($cleanups) === 1 && count($api->calls('sendMessage')) === 1 && count($api->calls('banChatMember')) === 1,
    'redelivery does not repeat the ban, confirmation or cleanup');

$bot = new EphemeralPanelBot($db);
$bot->roles[SP_CHAT.':10'] = 'administrator';
$spam = new SpamModule($bot);
$rule = $rules->rules(SP_CHAT, true)[0]['rule_id'];
$cb['message']['receiver_user'] = ['id' => 10];
$off = 'sp|'.SP_CHAT.'|off|'.$rule.'|1';
$wrong = $cb;
$wrong['from']['id'] = 800;
$spam->handleCallback($off, $wrong);
spCheck(!$bot->requests && $rules->rule(SP_CHAT, $rule)['enabled'], 'another admin cannot change the recipient’s rule');
$list = 'sp|'.SP_CHAT.'|list|0';
foreach ([$list, 'sp|'.SP_CHAT.'|view|'.$rule, $off, $list] as $data) {
    $spam->handleCallback($data, $cb);
}
$rows = json_decode(end($bot->requests)[1]['reply_markup'], true)['inline_keyboard'];
(new ChatSettingsModule($bot))->handleCallback(end($rows)[0]['callback_data'], $cb);
spCheck(!$rules->rule(SP_CHAT, $rule)['enabled'] && count($bot->requests) === 5, 'list, view, change and return to settings');
checkPanelEdits($bot);

$guard->handle(msg(101, '/unspam '.$rule, 10), 1001, false, SP_TIME + 2);
spCheck(count($api->calls('sendMessage')) === 2 && !isset($api->calls('sendMessage')[1][1]['ephemeral_message_parameters']),
    '/unspam keeps ordinary delivery');
$guard->handle(command(600, 10, msg(601, '')), 1600, false, SP_TIME + 5);
$inactive = array_slice($api->calls('sendMessage'), 2);
spCheck(count($inactive) === 2, 'inactive sample has an outcome and a warning');
onlyInitiator($inactive, 10);
foreach ($inactive as [, $post]) {
    spCheck(json_decode($post['reply_parameters'], true) === ['message_id' => 600], 'inactive sample reply uses its own command');
}

[$db, $rules, $settings, $api] = fixture();
$cleanups = [];
spHistory($db, 20, 19);
$db->prepare('INSERT INTO bot_users (bot_name,user_id,reg_date) VALUES (?,?,?)')
    ->execute(['@SpamTest', 20, gmdate('Y-m-d H:i:s', SP_TIME - 90000)]);
$api->fail['sendMessage'] = ['ok' => false, 'error_code' => 403];
$guard = new AntiSpam($rules, $settings, $api, 99, [800], '@SpamTest', null, $cleanup);
$guard->handle(command(), 1000, false, SP_TIME);
onlyInitiator($api->calls('sendMessage'), 10);
spCheck(!$api->calls('banChatMember') && count($api->calls('sendMessage')) === 1 && $cleanups === [[SP_CHAT, 100, SP_TIME, 1]],
    'failed delivery after delete-only moderation keeps cleanup and never retries publicly');

[$db, $rules, $settings, $api, $guard] = fixture();
semDebugEnable($db);
$guard->handle(command(), 1000, false, SP_TIME);
$private = array_values(array_filter($api->calls('sendMessage'), fn($call) => $call[1]['chat_id'] === 800));
spCheck(count($private) === 1 && !isset($private[0][1]['ephemeral_message_parameters']) && isset($private[0][1]['reply_markup']),
    'private debug and undo are independent of group confirmation delivery');
echo 'ephemeral_admin_checks='.($checks - $originalChecks)." passed\n";
