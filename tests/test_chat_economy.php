<?php

declare(strict_types=1);

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\WalletLedger;
use kirde\KobametalBot\Modules\{AiModule, EvaModule, Module, TreatModule, WalletModule};
use Medoo\Medoo;
use PDO;
use RuntimeException;

require dirname(__DIR__).'/vendor/autoload.php';

// Keep the real draw and its database interleaving, without Telegram or delays.
function sleep(int $seconds): int { return 0; }

function economyCheck(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

final class EconomyAi extends AiModule
{
    public ?string $reply = null;
    public int $aliases = 0;
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function handleChatComment(IncomingMessage $message): void { ++$this->aliases; }
    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
    {
        if ($this->reply === null) {
            $this->getProviderClass($forcedProvider); // actual disabled-chat exception
            throw new RuntimeException('Unexpected provider access');
        }
        return $this->reply;
    }
}

final class EconomyBot extends Bot
{
    public array $sent = [], $fixtures = [];
    public ?\Closure $duringSend = null;
    public array $finalResult = ['ok'=>true];

    public function __construct(string $name)
    {
        $host = getenv('TEST_MARIADB_HOST');
        $port = (int)getenv('TEST_MARIADB_PORT');
        $database = getenv('TEST_MARIADB_DATABASE');
        economyCheck($host && $port && $database, 'Requires the isolated MariaDB migration fixture');
        $pdo = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
            getenv('TEST_MARIADB_USER'), (string)getenv('TEST_MARIADB_PASSWORD'));
        $pdo->exec("SET time_zone='+00:00'");
        $this->db = new Medoo(['type'=>'mysql', 'pdo'=>$pdo, 'prefix'=>'ci_']);
        $this->botName = $name;
        $this->fixtures['question'] = $this->fixtures['ai'] = new EconomyAi($this);
        $this->fixtures['wallet'] = new WalletModule($this);
        $this->fixtures['eva'] = new EvaModule($this);
    }

    public function incoming(int $chat, int $user, int $id, string $text): IncomingMessage
    {
        $this->chatId = $chat;
        $this->userId = $user;
        $message = ['chat'=>['id'=>$chat, 'type'=>'supergroup'], 'message_id'=>$id,
            'from'=>['id'=>$user, 'first_name'=>"User $user"], 'text'=>$text];
        if (str_starts_with($text, '/')) {
            $message['entities'] = [['type'=>'bot_command', 'offset'=>0, 'length'=>strlen(explode(' ', $text)[0])]];
        }
        return $this->incomingMessage = new IncomingMessage('fixture', json_encode(['message'=>$message], JSON_THROW_ON_ERROR));
    }

    public function balance(int $chat, int $user): int
    {
        return (int)$this->db->get('bot_wallets', 'balance_milli', [
            'bot_name'=>$this->botName, 'chat_id'=>$chat, 'user_id'=>$user,
        ]);
    }
    public function getDbPrefix(): string { return 'ci_'; }
    public function getModule(string $name): ?Module { return $this->fixtures[$name] ?? null; }
    public function chatAiPolicy(int|string|null $chatId = null): array { return ['active'=>true, 'enabled'=>false]; }
    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return true; }
    public function chatRestriction($reply = true): bool { return false; }
    public function themeProfile(int|string|null $chatId = null): array { return ['alias_pattern'=>'assistant']; }
    public function log($text) {}
    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string
    {
        return $key.' '.implode(' ', $parameters)."\n";
    }
    public function th(string $key, array $parameters = [], int|string|null $chatId = null): string
    {
        return $this->t($key, $parameters, $chatId);
    }
    public function checkMemberStatus($chatId, $userId, ?array &$memberUser = null)
    {
        $memberUser = ['first_name'=>"Member $userId"];
        return 'member';
    }
    public function sendMessage($text, $param = [])
    {
        $this->sent[] = $text;
        if ($this->duringSend) {
            $callback = $this->duringSend;
            $this->duringSend = null;
            $callback();
        }
        return str_starts_with($text, 'eva.selected') ? $this->finalResult : ['ok'=>true];
    }
}

date_default_timezone_set('UTC');
$name = '@economy_'.bin2hex(random_bytes(6));
$other = $name.'_other';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/'.$name.'.missing');
$bot = new EconomyBot($name);
$second = new EconomyBot($name);
$otherBot = new EconomyBot($other);
$wallet = $bot->fixtures['wallet'];
$actions = new ChatActions($bot);
$ai = $bot->fixtures['ai'];
$chat = -random_int(10000000, 99999999);
$treatChat = $chat - 1;
$cache = new CacheHelper();
try {
    $bot->incoming($chat, 5, 5, '/q assistant');
    economyCheck(!$actions->aliasCheck('/q assistant') && !$actions->aliasCheck(' /q@fixture assistant')
        && $actions->aliasCheck('assistant?') && $ai->aliases === 1, 'commands bypass alias replies');

    foreach ([1=>'same', 2=>'same', 3=>'same', 4=>'same', 5=>'break'] as $user=>$text) {
        $bot->db->insert('bot_messages', ['bot_name'=>$name, 'chat_id'=>$chat, 'user_id'=>$user,
            'message_id'=>$user, 'type'=>'text', 'message'=>$text]);
    }
    $wallet->awardForMessage($name, $chat, 100, 4, 5000);
    $wallet->awardForMessage($name, $chat, 101, 5, 4300);
    foreach ([4, 5, 6] as $id) {
        $bot->incoming($chat, 4, $id, 'same');
        $actions->comboCheck();
    }
    economyCheck(!$bot->sent && $bot->balance($chat, 4) === 5000,
        'a later breaker, mismatched author or missing row cannot cause a charge');
    $bot->incoming($chat, 5, 5, 'break');
    $actions->comboCheck();
    $actions->comboCheck();
    economyCheck(count($bot->sent) === 1 && $bot->balance($chat, 5) === 300
        && $bot->balance($chat, 4) === 6000 && $bot->balance($chat, 1) === 1000, 'one combo penalty and reward');

    $actions->chatCheck('сука');
    $ai->reply = 'API Error: synthetic failure';
    $actions->chatCheck('сука');
    economyCheck(count($bot->sent) === 1 && $bot->balance($chat, 5) === 300, 'disabled AI and API errors skip moderation');
    $ai->reply = 'reworded';
    $actions->chatCheck('сука');
    $actions->chatCheck('сука');
    economyCheck($bot->balance($chat, 5) === 0 && count($bot->sent) === 2
        && str_contains($bot->sent[1], " 0.3\n"), 'independent second fine reports only the paid amount');
    $duplicate = $second->fixtures['wallet']->spendTokens($name, $chat, 5, 5, 2000, 'CHAT_CHECK_VIOLATION', 'MESSAGE');
    economyCheck(!$duplicate['spent'] && $duplicate['already_processed'] && !$duplicate['spent_milli'], 'duplicate is not a debit');

    $wallet->spendTokens($name, $chat, 4, 88, 1000, 'COMBO_BREAK_PENALTY', 'MESSAGE');
    $legacy = hash('sha256', "$name:message:$chat:88:4", true);
    $bot->db->update('bot_token_ledger', ['idem_key'=>$legacy], [
        'bot_name'=>$name, 'chat_id'=>$chat, 'user_id'=>4, 'ref_id'=>88, 'reason'=>'COMBO_BREAK_PENALTY',
    ]);
    $old = $wallet->spendTokens($name, $chat, 4, 88, 1000, 'COMBO_BREAK_PENALTY', 'MESSAGE');
    $new = $wallet->spendTokens($name, $chat, 4, 88, 2000, 'CHAT_CHECK_VIOLATION', 'MESSAGE');
    economyCheck($old['already_processed'] && !$old['spent'] && $new['spent'] && $bot->balance($chat, 4) === 3000,
        'legacy payment settles only its own reason');

    $ai->reply = null;
    $wallet->awardForMessage($name, $treatChat, 101, 6, 5000);
    $bot->db->insert('bot_users', ['bot_name'=>$name, 'user_id'=>6, 'user_first_name'=>'Sender']);
    $treat = new TreatModule($bot);
    $treat->handle($bot->incoming($treatChat, 6, 700000000, '/treat cake'), []);
    $treat->handle($bot->incomingMessage, []);
    economyCheck(count($bot->sent) === 3 && str_contains($bot->sent[2], 'treat.alone') && str_contains($bot->sent[2], 'cake')
        && $bot->balance($treatChat, 6) === 4000, 'disabled AI leaves the receipt and a single payment');
    $wallet->spendTokens($name, $treatChat, 6, 700000001, 1000, 'TREAT_SPEND', 'TREAT');
    $bot->db->update('bot_token_ledger', ['created_at'=>'2020-05-01 10:00:00'], ['bot_name'=>$name, 'ref_id'=>700000001]);
    $wallet->spendTokens($name, $chat, 4, 700000000, 1000, 'TREAT_SPEND', 'TREAT');
    $otherBot->fixtures['wallet']->awardForMessage($other, $treatChat, 101, 6, 5000);
    $otherBot->fixtures['wallet']->spendTokens($other, $treatChat, 6, 700000000, 1000, 'TREAT_SPEND', 'TREAT');
    $stats = new Stats($bot);
    $count = new \ReflectionMethod($stats, 'countTreats');
    economyCheck($count->invoke($stats, 24, $treatChat) === [6=>1]
        && $count->invoke($stats, 0, $treatChat, '2020-05-01 00:00:00', '2020-05-01 23:59:59') === [6=>1],
        'treat dates come from the scoped ledger without any archived message');
    economyCheck((new WalletLedger($bot->db->pdo, 'ci_', $name))->mismatchCount() === 0, 'all debits and rewards reconcile');

    $bot->sent = [];
    $bot->setState(Eva::nextDailyTitleStateKey($chat), 'Daily title');
    $bot->duringSend = static function () use ($second, $otherBot, $chat): void {
        $second->fixtures['eva']->handle($second->incoming($chat, 1, 200, '/eva'), []);
        economyCheck((new Eva($second))->pickEva($chat) && !$second->sent, 'overlapping command and scheduler cannot announce');
        (new Eva($otherBot))->pickEva($chat);
        economyCheck((bool)$otherBot->sent, 'other identities can draw independently in the same chat');
    };
    $bot->fixtures['eva']->handle($bot->incoming($chat, 1, 201, '/eva'), []);
    economyCheck((new Eva($second))->pickEva($chat) && !$second->sent, 'later scheduler skips an existing winner');
    $second->fixtures['eva']->handle($second->incoming($chat, 1, 202, '/eva'), []);
    $winner = $bot->fixtures['eva']->getCurrentEva($chat);
    $history = json_decode($bot->getState('eva_picks_'.$chat), true);
    economyCheck(count($bot->sent) === 4 && count($second->sent) === 1 && str_starts_with($second->sent[0], 'eva.today')
        && str_contains($second->sent[0], 'Daily title') && !$bot->getState(Eva::nextDailyTitleStateKey($chat))
        && $history === [$winner=>[date('Y-m-d')]], 'single winner, history, bonus and one-shot title');

    $bot->db->insert('bot_messages', ['bot_name'=>$name, 'chat_id'=>$treatChat, 'user_id'=>6, 'message_id'=>1, 'type'=>'text']);
    $bot->finalResult = ['ok'=>false];
    economyCheck(!(new Eva($bot))->pickEva($treatChat) && !$bot->getState('eva_current_'.$treatChat), 'definite failure is retryable');
    $second->finalResult = ['ok'=>false, 'delivery_uncertain'=>true];
    economyCheck(!(new Eva($second))->pickEva($treatChat) && $bot->getState('eva_current_'.$treatChat)
        && (new Eva($bot))->pickEva($treatChat), 'unknown final delivery reserves the winner and blocks another draw');
} finally {
    foreach (['bot_users','bot_messages','bot_wallets','bot_token_ledger','bot_state'] as $table) {
        $bot->db->delete($table, ['bot_name'=>[$name,$other]]);
    }
    $cache->delete('multiplier_'.$treatChat.'_6');
    $cache->delete('sweet_users_list_'.$treatChat);
}
echo "chat_economy=passed\n";
