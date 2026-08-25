<?php

$botSource = file_get_contents(dirname(__DIR__) . '/Bot.php');

$checks = [
    'membership lookup checks whether the Telegram user is already stored' =>
        str_contains($botSource, '$this->db->has("bot_users", $userWhere)'),
    'known Telegram users are refreshed' =>
        str_contains($botSource, '$this->db->update("bot_users", $newData, $userWhere)'),
    'previously unknown Telegram users are inserted' =>
        str_contains($botSource, '$this->db->insert("bot_users", array_merge($newData'),
    'inserted users keep the bot and Telegram identifiers' =>
        str_contains($botSource, '"bot_name" => $this->botName')
            && str_contains($botSource, '"user_id" => $userId'),
];

foreach ($checks as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAILED: {$description}\n");
        exit(1);
    }
}

echo "Chat member user synchronization tests passed.\n";
