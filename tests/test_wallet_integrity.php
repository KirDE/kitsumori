<?php

declare(strict_types=1);

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\WalletLedger;
use kirde\KobametalBot\Modules\WalletModule;
use Medoo\Medoo;

require dirname(__DIR__).'/vendor/autoload.php';

function walletCheck(bool $ok, string $reason): void
{
    if (!$ok) { throw new RuntimeException($reason); }
}

/** Run a second real transaction after the first one's snapshot and before its wallet write. */
final class InterleavedWalletPdo extends PDO
{
    public ?Closure $beforeWrite = null;

    public function __construct()
    {
        $host = getenv('TEST_MARIADB_HOST');
        $port = (int)getenv('TEST_MARIADB_PORT');
        $database = getenv('TEST_MARIADB_DATABASE');
        walletCheck($host && $port && $database, 'Requires the isolated MariaDB migration fixture');
        parent::__construct("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
            getenv('TEST_MARIADB_USER'), (string)getenv('TEST_MARIADB_PASSWORD'));
        $this->exec('SET SESSION innodb_lock_wait_timeout=3');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->beforeWrite && preg_match('/^\s*(INSERT INTO|UPDATE)\s+["`]?ci_bot_wallets/i', $query)) {
            $callback = $this->beforeWrite;
            $this->beforeWrite = null;
            $callback();
        }
        return parent::prepare($query, $options);
    }
}

final class WalletFixtureBot extends Bot
{
    public array $errors = [];

    public function __construct(PDO $pdo, string $name)
    {
        $this->botName = $name;
        $this->db = new Medoo(['type'=>'mysql', 'pdo'=>$pdo, 'prefix'=>'ci_']);
    }
    public function getDbPrefix(): string { return 'ci_'; }
    public function log($text) { $this->errors[] = $text; }
}

function auditCommand(string $bot, array $args, int $exitCode, string $expected): void
{
    $file = tempnam(sys_get_temp_dir(), 'wallet-test-');
    try {
        file_put_contents($file, <<<'PHP'
            <?php
            return [
                'dbHost'=>getenv('TEST_MARIADB_HOST'), 'dbPort'=>getenv('TEST_MARIADB_PORT'),
                'dbName'=>getenv('TEST_MARIADB_DATABASE'), 'dbUser'=>getenv('TEST_MARIADB_USER'),
                'dbPass'=>(string)getenv('TEST_MARIADB_PASSWORD'), 'dbPrefix'=>'ci_',
                'botName'=>'different_public_name', 'storageBotName'=>getenv('TEST_STORAGE_NAME'),
                'runtimeSettingsSource'=>'database',
            ];
            PHP);
        $process = proc_open([PHP_BINARY, dirname(__DIR__).'/cli_apply_decay.php', ...$args],
            [STDIN, ['pipe','w'], ['redirect',1]], $pipes, null,
            ['BOT_PLATFORM_CONFIG_FILE'=>$file, 'TEST_STORAGE_NAME'=>$bot] + getenv());
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $actual = proc_close($process);
        walletCheck($actual === $exitCode && str_contains($output, $expected), "wallet audit CLI exited $actual");
    } finally {
        unlink($file);
    }
}

// Keep fixture processes independent of any deployed runtime configuration.
$name = '@wallet_fixture_'.bin2hex(random_bytes(6));
$other = $name.'_other';
putenv('BOT_PLATFORM_CONFIG_FILE='.sys_get_temp_dir().'/'.$name.'.missing');
$pdo = new InterleavedWalletPdo();
$bot = new WalletFixtureBot($pdo, $name);
$primary = new WalletModule($bot);
$concurrent = new WalletModule(new WalletFixtureBot(new InterleavedWalletPdo(), $name));
$audit = new WalletLedger($pdo, 'ci_', $name);
$balance = static function () use ($bot, $name): int {
    return (int)$bot->db->get('bot_wallets', 'balance_milli', ['bot_name'=>$name, 'chat_id'=>-100, 'user_id'=>10]);
};

try {
    $pdo->beforeWrite = static function () use ($concurrent, $name): void {
        walletCheck($concurrent->awardForMessage($name, -100, 1, 10, 9900)['awarded'], 'concurrent first reward');
    };
    $result = $primary->awardForMessage($name, -100, 2, 10, 100);
    walletCheck($result['awarded'] && $result['balance'] === 10000 && $balance() === 10000,
        'two concurrent first rewards create one wallet');
    $bot->db->update('bot_wallets', ['reserved_milli'=>50], ['bot_name'=>$name]);
    $pdo->beforeWrite = static function () use ($concurrent, $name): void {
        walletCheck($concurrent->spendTokens($name, -100, 10, 1, 5000, 'IMAGE_GEN')['spent'], 'concurrent purchase');
    };
    $result = $primary->awardForMessage($name, -100, 3, 10, 100);
    walletCheck($result['balance'] === 5100 && $balance() === 5100, 'purchase stays deducted');
    walletCheck(!$primary->awardForMessage($name, -100, 3, 10, 100)['awarded'], 'duplicate is ignored');
    walletCheck((int)$bot->db->get('bot_wallets', 'reserved_milli', ['bot_name'=>$name]) === 50, 'preserve reservations');

    $bot->db->insert('bot_messages', ['bot_name'=>$name, 'chat_id'=>-100, 'user_id'=>10, 'message_id'=>4, 'type'=>'text']);
    $reaction = ['chat'=>['id'=>-100], 'message_id'=>4, 'user'=>['id'=>20]];
    $emoji = [['type'=>'emoji', 'emoji'=>'❤']];
    $pdo->beforeWrite = static function () use ($concurrent, $name): void {
        walletCheck($concurrent->awardForMessage($name, -100, 4, 10, 100)['awarded'], 'concurrent message reward');
    };
    $primary->handleReactionUpdate(['update_id'=>5, 'message_reaction'=>$reaction + ['new_reaction'=>$emoji]]);
    walletCheck($balance() === 5350, 'reaction and message rewards both credited');
    $primary->handleReactionUpdate(['update_id'=>6, 'message_reaction'=>$reaction + ['old_reaction'=>$emoji]]);
    walletCheck($balance() === 5200 && !$bot->errors && !$audit->mismatchCount(), 'reaction reversed and ledger reconciled');

    $pdo->beforeWrite = static function (): never { throw new RuntimeException('fixture interrupted'); };
    walletCheck(!$primary->awardForMessage($name, -100, 7, 10, 500)['awarded']
        && $balance() === 5200 && !$audit->mismatchCount(), 'failed wallet write rolls back the ledger');

    // Same combo message, four recipients and a different storage identity.
    foreach ([11=>1000, 12=>1000, 13=>1000, 14=>28] as $user=>$amount) {
        walletCheck($primary->awardForMessage($name, -100, 4, $user, $amount, ['type'=>'COMBO_STREAK_REWARD'])['awarded'],
            'distinct combo reward');
    }
    $bot->db->insert('bot_wallets', ['bot_name'=>$other, 'chat_id'=>-100, 'user_id'=>10, 'balance_milli'=>1]);
    walletCheck($audit->mismatchCount() === 0 && (new WalletLedger($pdo, 'ci_', $other))->mismatchCount() === 1,
        'audit is scoped by bot and catches a wallet without ledger entries');
    auditCommand($name, [], 2, 'retired');
    auditCommand($name, ['--check'], 0, 'wallet_mismatches=0');
    $bot->db->delete('bot_wallets', ['bot_name'=>$name, 'user_id'=>11]);
    $bot->db->update('bot_wallets', ['balance_milli'=>700], ['bot_name'=>$name, 'user_id'=>14]);
    walletCheck($audit->mismatchCount() === 2, 'missing wallet and incorrect balance both detected');
    auditCommand($name, ['--check'], 1, 'wallet_mismatches=2');
    $amounts = $bot->db->select('bot_token_ledger', 'amount_milli',
        ['bot_name'=>$name, 'user_id[>]'=>10, 'ORDER'=>['user_id'=>'ASC']]);
    walletCheck(array_map('intval', $amounts) === [1000, 1000, 1000, 28], 'audit preserves individual combo rows');
} finally {
    foreach (['bot_reaction_events','bot_message_reactions','bot_messages','bot_wallets','bot_token_ledger'] as $table) {
        $bot->db->delete($table, ['bot_name'=>[$name,$other]]);
    }
}
echo "wallet_integrity=passed\n";
