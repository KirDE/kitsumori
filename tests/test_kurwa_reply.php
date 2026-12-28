<?php

declare(strict_types=1);

use kirde\KobametalBot\{Bot, ChatActions};

require dirname(__DIR__).'/vendor/autoload.php';

final class KeywordSpellingBot extends Bot
{
    public array $sent = [];
    public function __construct(public array $profile) {}
    public function themeProfile(int|string|null $chatId = null): array { return $this->profile; }
    public function sendMessage($text, $param = []) { $this->sent[] = $text; }
}

$bot = new KeywordSpellingBot(['keywords'=>[
    ['keywords'=>['kurwa', 'курва'], 'match'=>'exact', 'reply'=>'Bobr'],
]]);
$actions = new ChatActions($bot);
foreach (['KURWA!', '«Курва»', 'kurwa in a sentence'] as $message) {
    $actions->keywordCheck($message);
}
$bot->profile = [];
$actions->keywordCheck('kurwa');
if ($bot->sent !== ['Bobr', 'Bobr']) {
    throw new RuntimeException('Both configured spellings must use the exact profile reply only for whole messages.');
}
echo "Configured keyword spelling test passed.\n";
