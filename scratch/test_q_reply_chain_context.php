<?php

declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/../Bot.php';
require_once __DIR__ . '/../IncomingMessage.php';
require_once __DIR__ . '/../Modules/Module.php';
require_once __DIR__ . '/../Modules/QuestionModule.php';
require_once __DIR__ . '/../Helpers/StringsHelper.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules\QuestionModule;

final class ReplyChainContextDb
{
    public function get(string $table, array|string $columns, array $where): mixed
    {
        $messageId = $where['AND']['message_id'] ?? null;
        if ($table === 'bot_messages' && $messageId === 200) {
            return [
                'user_id' => 20,
                'message' => 'У тебя на меня уже целое досье',
                'type' => 'text',
                'reply_to_message_id' => 100,
            ];
        }
        if ($table === 'bot_messages' && $messageId === 100) {
            return [
                'message_id' => 100,
                'user_id' => 10,
                'message' => 'Предыдущее сообщение собеседника',
                'type' => 'text',
                'reply_to_message_id' => 90,
            ];
        }
        if ($table === 'bot_messages' && $messageId === 90) {
            return [
                'message_id' => 90,
                'user_id' => 30,
                'message' => 'Начало длинной цепочки',
                'type' => 'text',
                'reply_to_message_id' => null,
            ];
        }
        if ($table === 'bot_users' && ($where['AND']['user_id'] ?? null) === 10) {
            return [
                'user_id' => 10,
                'user_first_name' => 'Earlier',
                'user_last_name' => 'User',
                'user_username' => 'earlier_user',
            ];
        }
        if ($table === 'bot_users' && ($where['AND']['user_id'] ?? null) === 30) {
            return [
                'user_id' => 30,
                'user_first_name' => 'Root',
                'user_last_name' => 'User',
                'user_username' => 'root_user',
            ];
        }
        return null;
    }
}

final class ReplyChainContextBot extends Bot
{
    public function __construct()
    {
    }
}

$bot = new ReplyChainContextBot();
$bot->botName = '@FixtureBot';
$bot->db = new ReplyChainContextDb();
$module = new QuestionModule($bot);
$method = new ReflectionMethod(QuestionModule::class, 'buildReplyPromptContext');
$method->setAccessible(true);
$result = $method->invoke($module, -100, [
    'message_id' => 200,
    'from' => [
        'id' => 20,
        'first_name' => 'Replied',
        'last_name' => 'User',
        'username' => 'replied_user',
    ],
    'text' => 'У тебя на меня уже целое досье',
]);

$prompt = $result['prompt'] ?? '';
$earlierPosition = strpos($prompt, 'Earlier message 100 from user');
$directPosition = strpos($prompt, 'Directly replied-to message 200 from user');
$assertions = [
    'direct reply author is explicit' => str_contains(
        $prompt,
        'Directly replied-to message 200 from user [Replied User, @replied_user, Telegram ID 20]'
    ),
    'omitted Telegram nested reply is restored from storage' => str_contains(
        $prompt,
        'Earlier message 100 from user [Earlier User, @earlier_user, Telegram ID 10]'
    ),
    'reply chain continues beyond one stored parent' => str_contains(
        $prompt,
        'Earlier message 90 from user [Root User, @root_user, Telegram ID 30]'
    ),
    'reply chain is ordered from earlier to direct message' =>
        $earlierPosition !== false && $directPosition !== false && $earlierPosition < $directPosition,
    'direct reply identity is returned for memory lookup' =>
        ($result['user_id'] ?? null) === 20 &&
        ($result['user_label'] ?? '') === 'Replied User, @replied_user, Telegram ID 20',
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}
