<?php
require_once __DIR__.'/Helpers/RuntimeConfig.php';
// cli_apply_decay.php
require __DIR__ . '/vendor/autoload.php';

use Medoo\Medoo;

// Disable time and memory limits for heavy operations
set_time_limit(0);
ini_set('memory_limit', '1G');

$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();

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

        // Determine time window duration
        $windowDuration = 900; // 15 minutes default
        if ($type === 'text') {
            $windowDuration = 60; // 1 minute for text messages
        }

        // Clean up window: remove older messages
        while (!empty($windows[$type]) && $windows[$type][0] < ($msgTime - $windowDuration)) {
            array_shift($windows[$type]);
        }

        $count = count($windows[$type]);
        $decayMultiplier = max(0.0, 1.0 - ($count * 0.1));

        // Add current message to window
        $windows[$type][] = $msgTime;

        // Determine if we need to apply decay or UNDO old decay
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
            $oldDecay = $meta['decay'] ?? 1.0;
            
            // Recover original amount
            if (isset($meta['decay'])) {
                if ($meta['decay'] > 0) {
                    $originalAmount = (int)round($ledger['amount_milli'] / $meta['decay']);
                } else {
                    // Estimate from len
                    $baseLen = $meta['len'] ?? 0;
                    if ($type === 'text') $originalAmount = $baseLen * 10;
                    else if ($type === 'photo') $originalAmount = 250 + $baseLen * 10;
                    else if ($type === 'video') $originalAmount = 500 + $baseLen * 10;
                    else if ($type === 'animation') $originalAmount = 500 + $baseLen * 10;
                    else if ($type === 'document') $originalAmount = 500 + $baseLen * 10;
                    else if ($type === 'voice') $originalAmount = -100;
                    else if ($type === 'audio') $originalAmount = 500;
                    else if ($type === 'sticker') $originalAmount = 100;
                    else $originalAmount = 100;
                    
                    $originalAmount = min($originalAmount, 3000); // cap max reward
                }
            } else {
                $originalAmount = (int)$ledger['amount_milli'];
            }

            $newAmount = (int)($originalAmount * $decayMultiplier);

            // Update if changed (either new decay differs, or amount differs)
            if ($newAmount !== (int)$ledger['amount_milli'] || $oldDecay != $decayMultiplier) {
                if ($decayMultiplier < 1.0) {
                    $meta['decay'] = $decayMultiplier;
                } else {
                    unset($meta['decay']); // Remove penalty entirely if 100%
                }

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
