<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../IncomingMessage.php';

use kirde\KobametalBot\IncomingMessage;

$payload = json_encode([
    'update_id' => 9001,
    'message_reaction' => [
        'chat' => ['id' => -100123, 'type' => 'supergroup'],
        'message_id' => 42,
        'date' => time(),
        'user' => ['id' => 7, 'first_name' => 'Test'],
        'old_reaction' => [],
        'new_reaction' => [['type' => 'emoji', 'emoji' => '❤']],
    ],
], JSON_UNESCAPED_UNICODE);

$incoming = new IncomingMessage('test_bot', $payload);
if ($incoming->type !== 'message_reaction') {
    throw new RuntimeException('message_reaction update was not detected.');
}
if (($incoming->data['message_reaction']['message_id'] ?? null) !== 42) {
    throw new RuntimeException('Reaction payload was modified unexpectedly.');
}
if ((int)round(100 * (1.0 - 9 * 0.1)) !== 10) {
    throw new RuntimeException('Reaction milli-token rounding is not stable.');
}
$walletSource = file_get_contents(__DIR__ . '/../Modules/WalletModule.php');
if (!str_contains($walletSource, "'REACTION_ROUNDING_ADJUSTMENT' => 'wallet.type_reaction'")) {
    throw new RuntimeException('Reaction rounding adjustments are not grouped in /bd.');
}

$syntheticEditPayload = json_encode([
    'update_id' => 9002,
    'edited_message' => [
        'message_id' => 43,
        'from' => ['id' => 7, 'first_name' => 'Test'],
        'chat' => ['id' => -100123, 'type' => 'supergroup'],
        'date' => time() - 10,
        'edit_date' => time(),
        'text' => '/image fox in a spacesuit',
        'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]],
    ],
], JSON_UNESCAPED_UNICODE);

$syntheticEdit = new IncomingMessage('test_bot', $syntheticEditPayload);
if ($syntheticEdit->type !== 'edited_message') {
    throw new RuntimeException('Synthetic reaction edit was not detected as edited_message.');
}
if (!$syntheticEdit->hasSameStoredContent('/image fox in a spacesuit')) {
    throw new RuntimeException('An unchanged reaction edit would re-run its command.');
}
if ($syntheticEdit->hasSameStoredContent('/image different prompt')) {
    throw new RuntimeException('A real content edit would be suppressed.');
}
if (!$syntheticEdit->containsBotCommand()) {
    throw new RuntimeException('An edited command would be executed again.');
}

$plainEditPayload = json_encode([
    'update_id' => 9003,
    'edited_message' => [
        'message_id' => 44,
        'from' => ['id' => 7, 'first_name' => 'Test'],
        'chat' => ['id' => -100123, 'type' => 'supergroup'],
        'date' => time() - 10,
        'edit_date' => time(),
        'text' => 'corrected plain message',
    ],
], JSON_UNESCAPED_UNICODE);
if ((new IncomingMessage('test_bot', $plainEditPayload))->containsBotCommand()) {
    throw new RuntimeException('A plain edited message was mistaken for a command.');
}

echo "Message reaction parsing test passed.\n";
