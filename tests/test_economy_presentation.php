<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatActions, IncomingMessage, TelegramApiClient};
use kirde\KobametalBot\Helpers\{CacheHelper, ChatSettingsRepository, ImageError, ImageOrder, WalletLedger};
use kirde\KobametalBot\Modules\{AiModule, Module, TreatModule, WalletModule};
use Medoo\Medoo;

require dirname(__DIR__) . '/vendor/autoload.php';
putenv('BOT_PLATFORM_CONFIG_FILE=' . sys_get_temp_dir() . '/missing-' . bin2hex(random_bytes(6)));

function presentationCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

// Match the wallet's MySQL statements on an isolated SQLite database.
final class PresentationPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace([' FOR UPDATE', 'DATE_SUB(NOW(), INTERVAL 10 MINUTE)'],
            ['', "datetime('now','-10 minutes')"], $query), $options);
    }
}

final class PresentationAi extends AiModule
{
    public array $prompts = [];
    public function __construct(Bot $bot) { Module::__construct($bot); }
    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
    {
        $this->prompts[] = [$prompt, $fixedPrompt];
        return $fixedPrompt === '' ? null : 'Please rephrase.';
    }
}

final class PresentationBot extends Bot
{
    public WalletModule $wallet;
    public PresentationAi $ai;
    public string $locale = 'en';
    public array $sent = [], $responses = [];

    public function __construct(int $chat, array $profile)
    {
        $config = [
            'botName'=>'presentation', 'botApiToken'=>'200:fixture', 'superAdminIds'=>[],
            'profiles'=>['default'=>$profile + ['features'=>[], 'modules'=>['wallet','treat']]],
            'translationCatalogues'=>['en'=>['fixture'=>['summary'=>'Custom {emoji} {balance} {currency}']]],
        ];
        $pdo = new PresentationPdo('sqlite::memory:');
        $pdo->exec('CREATE TABLE bot_messages(id INTEGER PRIMARY KEY, bot_name, chat_id INT, user_id INT, message_id INT, message, type, date);
            CREATE TABLE bot_message_edits(bot_name, chat_id INT, user_id INT, message_id INT);
            CREATE TABLE bot_users(bot_name, user_id INT, user_first_name, user_username);
            CREATE TABLE bot_wallets(bot_name, chat_id INT, user_id INT, balance_milli INT, reserved_milli INT,
                UNIQUE(bot_name, chat_id, user_id));
            CREATE TABLE bot_token_ledger(id INTEGER PRIMARY KEY, bot_name, chat_id INT, user_id INT,
                amount_milli INT, reason, ref_type, ref_id INT, idem_key BLOB UNIQUE, meta);');
        parent::__construct($config, new Medoo(['type'=>'sqlite', 'pdo'=>$pdo]),
            new TelegramApiClient($config, static fn() => throw new RuntimeException('Unexpected Telegram request')));
        $this->chatId = $chat;
        $this->userId = 4;
        $this->wallet = new WalletModule($this);
        $this->ai = new PresentationAi($this);
    }

    public function incoming(int $id, string $text): IncomingMessage
    {
        $this->messageId = $id;
        $message = ['chat'=>['id'=>$this->chatId, 'type'=>'supergroup'], 'message_id'=>$id,
            'from'=>['id'=>$this->userId, 'first_name'=>'A <B>'], 'text'=>$text];
        if (str_starts_with($text, '/')) {
            $message['entities'] = [['type'=>'bot_command', 'offset'=>0, 'length'=>strlen(explode(' ', $text)[0])]];
        }
        return $this->incomingMessage = new IncomingMessage('fixture', json_encode(['message'=>$message], JSON_THROW_ON_ERROR));
    }

    public function chatSettingsRepository(): ?ChatSettingsRepository { return null; }
    public function chatLocale(int|string|null $chatId = null): string { return $this->locale; }
    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool { return true; }
    public function chatRestriction($reply = true): bool { return false; }
    public function getModule(string $name): ?Module { return ['wallet'=>$this->wallet, 'ai'=>$this->ai][$name] ?? null; }
    public function log($text) {}
    protected function send($url, $postString, $retries = 0)
    {
        $this->sent[] = $postString;
        return array_shift($this->responses) ?? ['ok'=>true, 'result'=>['message_id'=>10]];
    }
}

$profiles = [
    'Cedar &lt;b&gt;&amp;' => [
        'economy'=>['currency'=>'Cedar <b>&', 'emoji'=>['coin'=>'12345', 'spend'=>'12346', 'reward'=>'12347']],
        'translations'=>['wallet.balance'=>'fixture.summary'],
        'prompts'=>['treat'=>'Forest style', 'penalty'=>['Forest style']],
    ],
    'Nebula' => [
        'economy'=>['currency'=>['en'=>'Nebula','default'=>'Cosmos'], 'emoji'=>['coin'=>'54321','spend'=>'2"><b>']],
        'prompts'=>['treat'=>'Space style', 'penalty'=>'Space style'],
    ],
    'coins' => [],
];
$chat = -random_int(10000000, 99999999);
$cache = new CacheHelper();
$expected = null;
foreach ($profiles as $currency => $profile) {
    $bot = new PresentationBot($chat, $profile);
    $wallet = $bot->wallet;
    $award = $wallet->awardForMessage($bot->botName, $chat, 100, 4, 5789);
    presentationCheck($award['awarded'] && $award['balance'] === 5789, 'same initial award');
    $wallet->handle($bot->incoming(101, '/balance'), []);
    $balance = $bot->sent[0]['text'];
    presentationCheck(str_contains($balance, '5.79') && str_contains($balance, $currency), 'balance and rounding');
    presentationCheck(str_contains($balance, 'Custom') === isset($profile['translations']), 'per-profile localized template');
    $coinId = $profile['economy']['emoji']['coin'] ?? null;
    presentationCheck(str_contains($balance, $coinId ? 'emoji-id="'.$coinId.'"' : '🪙'), 'coin icon');
    presentationCheck(str_contains($wallet->getDescription(), $currency), 'wallet help currency');
    presentationCheck(!ImageOrder::affordable($bot, 9000), 'image price check');
    presentationCheck(str_contains($bot->sent[1]['text'], $currency) && str_contains($bot->sent[1]['text'], '5.79')
        && !str_contains($bot->sent[1]['text'], '2"><b>'), 'image order, invalid icon rejected');
    presentationCheck(str_contains(ImageError::notice($bot, 'timeout', 'gemini'), $currency), 'image failure label');
    try {
        $treat = new TreatModule($bot);
        $treat->handle($bot->incoming(102, '/treat <cake>'), []);
        $treat->handle($bot->incomingMessage, []);
        $receipt = $bot->sent[2]['text'];
        presentationCheck(count($bot->sent) === 3 && str_contains($receipt, $currency) && str_contains($receipt, '4.79')
            && str_contains($receipt, '&lt;cake&gt;') && str_contains($receipt, 'A &lt;B&gt;'), 'single escaped treat receipt');
    } finally {
        $cache->delete('multiplier_'.$chat.'_4');
        $cache->delete('sweet_users_list_'.$chat);
    }
    $order = ImageOrder::open($bot, $bot->incoming(103, '/image'), 1250, 'IMAGE_GEN', []);
    presentationCheck($order !== null, 'paid order');
    $order->complete();
    $bot->incoming(104, 'test');
    $actions = new ChatActions($bot);
    $actions->chatCheck('сука');
    presentationCheck(str_contains($bot->sent[3]['text'], $currency), 'moderation debit');
    [$treatPrompt, $penaltyPrompt] = [$bot->ai->prompts[0][0], $bot->ai->prompts[1][1]];
    presentationCheck(str_contains($treatPrompt, '<cake>') && str_contains($penaltyPrompt, 'false'), 'prompt context');
    foreach (['Forest style', 'Space style'] as $style) {
        $active = ($profile['prompts']['treat'] ?? null) === $style;
        presentationCheck(str_contains($treatPrompt, $style) === $active && str_contains($penaltyPrompt, $style) === $active,
            'profile instructions isolated');
    }
    foreach ([1=>'same', 2=>'same', 3=>'same', 4=>'break'] as $user => $text) {
        $bot->db->insert('bot_messages', ['bot_name'=>$bot->botName, 'chat_id'=>$chat,
            'message_id'=>$user, 'user_id'=>$user, 'type'=>'text', 'message'=>$text]);
    }
    $bot->incoming(4, 'break');
    $actions->comboCheck();
    $combo = $bot->sent[4]['text'];
    presentationCheck(substr_count($combo, $currency) === 4 && str_contains($combo, '1.539')
        && substr_count($combo, '0.513') === 3, 'partial penalty and three precise rewards');
    foreach (['/bd', '/topcoins', '/topspend', '/toppenalty', '/topshit'] as $index => $command) {
        $wallet->handle($bot->incoming(110 + $index, $command), []);
        presentationCheck(str_contains($bot->sent[5 + $index]['text'], $currency), 'localized '.$command);
    }
    $all = implode("\n", array_column($bot->sent, 'text'));
    presentationCheck(!str_contains($all, 'FoxCoin') && !str_contains($all, '🦊') && !str_contains($all, '{currency}'),
        'no inherited theme or unresolved label');
    if (!$profile) {
        presentationCheck(!str_contains($all, 'tg-emoji') && !str_contains($all, 'Cedar') && !str_contains($all, 'Nebula'),
            'neutral text and icons');
    }
    $rows = $bot->db->pdo->query('SELECT user_id, amount_milli, reason, ref_type, ref_id, idem_key
        FROM bot_token_ledger ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $expected ??= $rows;
    presentationCheck($rows === $expected && array_column($rows, 'amount_milli') === [5789, -1000, -1250, -2000, -1539, 513, 513, 513]
        && (new WalletLedger($bot->db->pdo, '', $bot->botName))->mismatchCount() === 0, 'identical ledger, keys and balances');
    $bot->locale = 'es';
    $translated = $profile['economy']['currency']['default'] ?? ($profile ? $currency : 'monedas');
    presentationCheck(str_contains($wallet->getDescription(), $translated), 'localized currency fallback');
}

$bot = new PresentationBot($chat, reset($profiles));
$bot->incoming(22, '/balance');
$failure = ['ok'=>false, 'error_code'=>400, 'description'=>'CUSTOM_EMOJI_INVALID'];
$bot->responses = [$failure];
$bot->wallet->handle($bot->incomingMessage, []);
presentationCheck(count($bot->sent) === 2 && str_contains($bot->sent[0]['text'], 'tg-emoji')
    && !str_contains($bot->sent[1]['text'], 'tg-emoji') && str_contains($bot->sent[1]['text'], '🪙')
    && $bot->sent[1]['reply_to_message_id'] === 22, 'rejected custom emoji fall back to Unicode once');
$bot->responses = [$failure + ['delivery_uncertain'=>true]];
$bot->wallet->handle($bot->incomingMessage, []);
presentationCheck(count($bot->sent) === 3, 'no repeat on ambiguous delivery');
echo "economy_presentation=passed\n";
