<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, IncomingMessage, Stats, TelegramApiClient};
use kirde\KobametalBot\Helpers\{PlatformDatabase, ReactionHandler, WalletLedger};
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(6)));

function expectReaction(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

if (!getenv('TEST_MARIADB_HOST') || !getenv('TEST_MARIADB_DATABASE')) {
    throw new RuntimeException('An isolated test database is required');
}
$pdo = PlatformDatabase::connect([
    'dbHost'=>getenv('TEST_MARIADB_HOST'), 'dbPort'=>getenv('TEST_MARIADB_PORT') ?: 3306,
    'dbName'=>getenv('TEST_MARIADB_DATABASE'), 'dbUser'=>getenv('TEST_MARIADB_USER'),
    'dbPass'=>(string)getenv('TEST_MARIADB_PASSWORD'),
]);
$db = new Medoo(['type'=>'mysql', 'pdo'=>$pdo, 'prefix'=>'ci_']);

// Upgrade an isolated copy with an outstanding historical award.
$pdo->exec('CREATE TEMPORARY TABLE old_bot_message_reactions LIKE ci_bot_message_reactions');
$pdo->exec('ALTER TABLE old_bot_message_reactions MODIFY reaction_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
$pdo->exec("INSERT INTO old_bot_message_reactions
    (bot_name,chat_id,message_id,message_user_id,actor_type,actor_id,reaction_key,awarded_milli)
    VALUES ('legacy',-1,2,3,'user',4,'emoji:😀',123)");
$pdo->exec(str_replace('{{prefix}}','old_',file_get_contents(dirname(__DIR__).'/migrations/030_reaction_keys.sql')));
expectReaction((int)$pdo->query("SELECT awarded_milli FROM old_bot_message_reactions WHERE reaction_key='emoji:😀'")->fetchColumn()===123,
    'Migration retained the original award');

final class ReactionFixture extends Bot
{
    public function __construct(Medoo $db, string $name, bool $wallet)
    {
        $config = [
            'dbPrefix'=>'ci_', 'storageBotName'=>$name, 'botName'=>'name_'.$name,
            'botApiToken'=>'fixture-'.$name, 'profiles'=>['default'=>[
                'modules'=>$wallet ? ['wallet'] : [], 'features'=>[], 'activation_required'=>false,
            ]],
        ];
        parent::__construct($config, $db, new TelegramApiClient($config, static function (): never {
            throw new RuntimeException('Unexpected Telegram call');
        }));
    }

    public function deliver(array $update): void
    {
        $this->processUpdate(new IncomingMessage($this->telegramUsername(), json_encode($update, JSON_THROW_ON_ERROR)));
        expectReaction(http_response_code()!==503,'Reaction failed while processing an update');
    }

    public function log($text) {}

    public function report(int $chat): array
    {
        return (new ReflectionMethod(Stats::class,'countReactionStats'))->invoke(new Stats($this),24,$chat);
    }
}

function reactionEvent(int $id, array $old, array $new, int $actor = 20, string $type = 'user', int $chat = -11, int $message = 7): array
{
    return ['update_id'=>$id,'message_reaction'=>[
        'chat'=>['id'=>$chat], 'message_id'=>$message, $type=>['id'=>$actor],
        'old_reaction'=>$old,'new_reaction'=>$new,
    ]];
}

$names = ['stats_'.bin2hex(random_bytes(7)), 'wallet_'.bin2hex(random_bytes(7))];
$plain = new ReactionFixture($db,$names[0],false);
$paid = new ReactionFixture($db,$names[1],true);
$one = ['type'=>'emoji','emoji'=>'😀'];
$two = ['type'=>'emoji','emoji'=>'😁'];
$custom = ['type'=>'custom_emoji','custom_emoji_id'=>'9876543210123456789'];
$ledger = static fn(Bot $bot) => array_map('intval', $db->select('bot_token_ledger','amount_milli',
    ['bot_name'=>$bot->botName, 'ORDER'=>['id'=>'ASC']]));
$both = static function(array $event) use ($plain,$paid): void {
    foreach ([$plain,$paid] as $bot) {
        $bot->deliver($event);
        $bot->deliver($event);
    }
    expectReaction($plain->report(-11)===$paid->report(-11),'Reports must agree after each duplicate');
};
try {
    foreach ($names as $name) {
        foreach ([[-11,7,30], [-12,7,31], [-11,8,32]] as [$chat,$message,$recipient]) {
            $db->insert('bot_messages',['bot_name'=>$name,'chat_id'=>$chat,'message_id'=>$message,'user_id'=>$recipient,'type'=>'text']);
        }
    }
    $both(reactionEvent(1,[],[$one,$one]));
    expectReaction($ledger($paid)===[150],'A duplicate reaction pays only once');
    $both(reactionEvent(2,[$one],[$two]));
    expectReaction($ledger($paid)===[150,-150,150],'Replacement reverses the exact original award before paying');
    $both(reactionEvent(1,[],[$one]));
    expectReaction($ledger($paid)===[150,-150,150],'Late duplicate must not resurrect an earlier emoji');
    $both(reactionEvent(3,[$two],[$one,$two,$custom]));
    $both(reactionEvent(4,[],[$one],20,'actor_chat'));
    $before = $ledger($paid);
    $both(reactionEvent(5,[],[$one],30));
    $both(['update_id'=>6,'message_reaction_count'=>['chat'=>['id'=>-11],'message_id'=>7,
        'reactions'=>[['type'=>$one,'total_count'=>200]]]]);
    expectReaction($plain->report(-11)['stats']===['reactions_received'=>[30=>5], 'reactions_given'=>[20=>3,30=>1]],
        'Preserve distinct emoji and actor types. Anonymous counts never imply individual reactions');
    expectReaction($ledger($paid)===$before && count($before)===6,'Self-reactions are visible and unpaid');
    $saved = $db->get('bot_message_reactions','reaction_json',['bot_name'=>$plain->botName,'reaction_key'=>'custom_emoji:'.$custom['custom_emoji_id']]);
    expectReaction(json_decode($saved,true)===$custom,'Custom emoji IDs retain their exact representation');
    $both(reactionEvent(7,[$one,$two,$custom],[]));
    $both(reactionEvent(8,[$one],[],20,'actor_chat'));
    $both(reactionEvent(9,[$one],[],30));
    expectReaction(!$plain->report(-11)['stats'] && count($ledger($paid))===10 && array_sum($ledger($paid))===0,
        'Removal reverses every outstanding award once, including decayed awards');
    expectReaction((new WalletLedger($pdo,'ci_',$paid->botName))->mismatchCount()===0,'Wallet balances reconcile');
    $both(reactionEvent(10,[],[$one],chat:-12));
    $both(reactionEvent(11,[],[$one],message:8));
    expectReaction($plain->report(-11)['stats']['reactions_received']===[32=>1]
        && $plain->report(-12)['stats']['reactions_received']===[31=>1],'Independent message and chat keys');
    $before = $ledger($paid);
    (new ReactionFixture($db,$paid->botName,false))->deliver(reactionEvent(12,[$one],[],message:8));
    expectReaction(!$paid->report(-11)['stats'] && $plain->report(-11)['stats'] && $ledger($paid)===$before,
        'Disabling Wallet leaves its history intact and updates just this bot');
    (new ReactionFixture($db,$plain->botName,true))->deliver(reactionEvent(12,[$one],[],message:8));
    expectReaction(!$ledger($plain) && !$db->has('bot_wallets',['bot_name'=>$plain->botName]),
        'Statistics never touch financial tables, and an unpaid reaction cannot be reversed into a debit');
    try {
        (new ReactionHandler($plain))->handle(reactionEvent(13,[$one],[$two],chat:-12),
            static function(array $event): int {
                if ($event['action']==='add') throw new RuntimeException('interrupted');
                return 0;
            });
        throw new RuntimeException('Interrupted replacement accepted');
    } catch (RuntimeException $error) {
        expectReaction($error->getMessage()==='interrupted' && $db->has('bot_message_reactions',
            ['bot_name'=>$plain->botName,'chat_id'=>-12,'reaction_key'=>'emoji:😀']), 'Failed replacement rolls back its removal');
    }
} finally {
    foreach (['bot_reaction_events','bot_message_reactions','bot_messages','bot_wallets','bot_token_ledger'] as $table) {
        $db->delete($table,['bot_name'=>$names]);
    }
}
echo "reaction_statistics=passed\n";
