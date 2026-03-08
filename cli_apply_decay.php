<?php
// cli_apply_decay.php
require __DIR__ . '/vendor/autoload.php';

use Medoo\Medoo;

// Disable time and memory limits for heavy operations
set_time_limit(0);
ini_set('memory_limit', '1G');

$config = include __DIR__ . '/config.php';

// Initialization relies on the structure from Bot.php
$db = new Medoo([
    'type' => 'mysql',
    'database' => 'ingress_missions',
    'host' => 'localhost',
    'username' => $config['dbUser'],
    'password' => $config['dbPass'],
    'charset' => 'utf8mb4',
    'port' => $config['dbPort'] ?? 3306,
    'prefix' => $config['dbPrefix'] ?? '',
    'option' => [
        PDO::ATTR_CASE => PDO::CASE_NATURAL
    ]
]);

echo "Starting decay application process...\n";

$prefix = $config['dbPrefix'] ?? '';
// 1. Get unique (chat_id, user_id) pairs
$pairs = $db->query("SELECT DISTINCT chat_id, user_id, bot_name FROM {$prefix}bot_messages")->fetchAll(PDO::FETCH_ASSOC);
$totalPairs = count($pairs);
echo "Found $totalPairs unique (chat_id, user_id) pairs.\n";

$processedLedgers = 0;
$updatedLedgers = 0;

foreach ($pairs as $index => $pair) {
    if (empty($pair['chat_id']) || empty($pair['user_id'])) continue;

    $chatId = $pair['chat_id'];
    $userId = $pair['user_id'];
    $botName = $pair['bot_name'];

    // Fetch all messages for this pair, ordered by date ASC
    $messages = $db->select("bot_messages", [
        "id", "type", "date"
    ], [
        "AND" => [
            "bot_name" => $botName,
            "chat_id" => $chatId,
            "user_id" => $userId
        ],
        "ORDER" => ["date" => "ASC"]
    ]);

    // Windows by type: ['text' => [time1, time2], 'photo' => [time1]]
    $windows = [];

    foreach ($messages as $msg) {
        $type = $msg['type'];
        $msgTime = strtotime($msg['date']);
        $msgId = $msg['id'];

        if (!isset($windows[$type])) {
            $windows[$type] = [];
        }

        // Clean up window: remove older than 15 mins (900 seconds)
        while (!empty($windows[$type]) && $windows[$type][0] < ($msgTime - 900)) {
            array_shift($windows[$type]);
        }

        $count = count($windows[$type]);
        $decayMultiplier = max(0.0, 1.0 - ($count * 0.1));

        // Add current message to window
        $windows[$type][] = $msgTime;

        if ($decayMultiplier < 1.0) {
            // Find if there corresponds a CHAT_REWARD ledger entry
            $ledger = $db->get("bot_token_ledger", [
                "amount_milli", "meta"
            ], [
                "AND" => [
                    "reason" => "CHAT_REWARD",
                    "ref_type" => "MESSAGE",
                    "ref_id" => $msgId
                ]
            ]);

            if ($ledger) {
                $meta = json_decode($ledger['meta'] ?? '{}', true);
                if (!isset($meta['decay'])) {
                    $originalAmount = (int)$ledger['amount_milli'];
                    $newAmount = (int)($originalAmount * $decayMultiplier);
                    $meta['decay'] = $decayMultiplier;

                    $db->update("bot_token_ledger", [
                        "amount_milli" => $newAmount,
                        "meta" => json_encode($meta)
                    ], [
                        "AND" => [
                            "reason" => "CHAT_REWARD",
                            "ref_type" => "MESSAGE",
                            "ref_id" => $msgId
                        ]
                    ]);
                    $updatedLedgers++;
                }
                $processedLedgers++;
            }
        }
    }

    if (($index + 1) % 100 === 0) {
        echo "Processed " . ($index + 1) . " / $totalPairs pairs...\n";
    }
}

echo "Decay applied! Updated $updatedLedgers ledger records.\n\n";

echo "Rebuilding wallets from ledger...\n";

// Clear existing wallets
$db->delete("bot_wallets", []);

// Sum by bot_name, chat_id, user_id
$summaries = $db->select("bot_token_ledger", [
    "bot_name",
    "chat_id",
    "user_id",
    "total" => \Medoo\Medoo::raw("SUM(amount_milli)")
], [
    "GROUP" => ["bot_name", "chat_id", "user_id"]
]);

foreach ($summaries as $row) {
    if (!empty($row['bot_name']) && !empty($row['chat_id']) && !empty($row['user_id'])) {
        $db->insert("bot_wallets", [
            "bot_name" => $row['bot_name'],
            "chat_id" => $row['chat_id'],
            "user_id" => $row['user_id'],
            "balance_milli" => (int)$row['total'],
            "reserved_milli" => 0
        ]);
    }
}

echo "Wallets rebuilt! Everything is done.\n";
