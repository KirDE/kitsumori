<?php

declare(strict_types=1);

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

echo "Message reaction parsing test passed.\n";
