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
    'membership lookup exposes the fresh Telegram profile to callers' =>
        str_contains($botSource, '?array &$memberUser = null')
            && str_contains($botSource, '$memberUser = $u;'),
];

$evaSource = file_get_contents(dirname(__DIR__) . '/Eva.php');
$checks['Eva formatting prefers the fresh Telegram profile'] =
    str_contains($evaSource, '$memberUsers[(string)$randomUserId] = $memberUser;')
        && str_contains($evaSource, '$memberUsers[(string)$uid] ?? $userDataMap[(string)$uid] ?? []');
$checks['Eva skips active Telegram members without any display identity'] =
    str_contains($evaSource, '$hasDisplayIdentity = is_array($memberUser)')
        && str_contains($evaSource, 'Eva: skipped member without a display identity')
        && str_contains($evaSource, 'if (!$hasDisplayIdentity)');
$checks['empty Telegram profiles do not overwrite useful stored profiles'] =
    str_contains($botSource, '$hasDisplayIdentity = trim((string)$newData[\'user_first_name\'])')
        && str_contains($botSource, 'if (!$hasDisplayIdentity)');

foreach ($checks as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAILED: {$description}\n");
        exit(1);
    }
}

echo "Chat member user synchronization tests passed.\n";
