<?php

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\WalletModule;

require_once __DIR__ . '/vendor/autoload.php';

// Initialize Bot
$bot = new Bot(null, null, '{}'); 

// If constructor exited early, manually trigger initialization
$bot->db = $bot->initDatabase();
$bot->registerModules();

$db = $bot->db;

// Find WalletModule
$walletModule = null;
foreach ($bot->getModules() as $mod) {
    if ($mod->getName() === 'wallet') {
        $walletModule = $mod;
        break;
    }
}

if (!$walletModule) {
    die("WalletModule not found.\n");
}

echo "Starting retroactive import of messages into FoxCoin wallets...\n";

// Configuration for retro-import
$imageCost = 10000; // 10.0 tokens
$textMilliPerChar = 10; // 1 token per 100 chars

// Pagination settings for memory efficiency
$chunkSize = 500;
$offset = 0;

$count = 0;
$awardedCount = 0;
$deductedCount = 0;
$skippedCount = 0;

while (true) {
    // Fetch a chunk of historical messages
    $messages = $db->select("bot_messages", "*", [
        "ORDER" => ["id" => "ASC"],
        "LIMIT" => [$offset, $chunkSize]
    ]);

    if (empty($messages)) {
        break;
    }

    foreach ($messages as $msg) {
        $count++;
        $botName = $msg['bot_name'];
        $chatId = (int)$msg['chat_id'];
        $userId = (int)$msg['user_id'];
        $messageId = (int)$msg['message_id'];
        $text = $msg['message'] ?? '';
        $type = $msg['type'] ?? 'text';

        // 1. Check if it's an image generation command
        $isImageCmd = false;
        $lowerText = strtolower($text);
        if (strpos($lowerText, '/i') === 0) {
            $isImageCmd = true;
        }

        if ($isImageCmd) {
            // Spend tokens for image
            $res = $walletModule->spendTokens($botName, $chatId, $userId, $messageId, $imageCost, 'IMAGE_GEN', 'MESSAGE', ['retro' => true, 'text' => $text]);
            if ($res['spent']) {
                $deductedCount++;
            } else {
                $skippedCount++;
            }
        } else {
            // Reward for message (unless it's some other command we don't reward)
            if (strpos($text, '/') === 0) {
                $skippedCount++;
                continue;
            }

            // Calculate reward
            $amountMilli = mb_strlen($text) * $textMilliPerChar;
            
            $fixedRewards = [
                'photo' => 500,
                'video' => 1000,
                'animation' => 500,
                'document' => 500,
                'voice' => 200,
                'audio' => 500,
                'sticker' => 50,
                'emoji' => 20,
                'dice' => 20,
                'poll' => 500,
                'video_note' => 1000,
                'location' => 300,
                'contact' => 300
            ];

            if (isset($fixedRewards[$type])) {
                $amountMilli += $fixedRewards[$type];
            }

            // Apply max limit
            $amountMilli = min($amountMilli, 5000);

            if ($amountMilli > 0) {
                $res = $walletModule->awardForMessage($botName, $chatId, $messageId, $userId, (int)$amountMilli, ['retro' => true, 'type' => $type]);
                if ($res['awarded']) {
                    $awardedCount++;
                } else {
                    $skippedCount++;
                }
            } else {
                $skippedCount++;
            }
        }

        if ($count % 100 === 0) {
            echo "Processed $count messages...\n";
        }
    }

    $offset += $chunkSize;
    // Clear Medoo log/cache if needed to keep memory low
    // $db->pdo = null; // Too aggressive usually, but Medoo might collect logs
}

echo "\nDone!\n";
echo "Total processed: $count\n";
echo "Awarded transactions: $awardedCount\n";
echo "Deducted transactions (Image commands): $deductedCount\n";
echo "Skipped (already processed or invalid): $skippedCount\n";
