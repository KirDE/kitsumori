<?php
/**
 * Migration script: extract historical Eva picks from logs.
 * 
 * Supports multiple log formats:
 *   1. JSON API responses: {"ok":true,"result":{...}} with text_mention entities
 *   2. SanitizedBeforeSplit lines with tg://user?id= links
 *   3. SanitizedBeforeSplit lines with @username mentions
 * 
 * Run on the server: php scratch/migrate_eva_picks.php [log_dir]
 * Default log_dir: ../logs/
 * To scan scratch: php scratch/migrate_eva_picks.php scratch/
 */

require_once __DIR__ . '/../vendor/autoload.php';

$config = include __DIR__ . '/../config.php';

$targetChatId = '-1009000000004';
$botName = '@' . ($config['botName'] ?? '');

// Allow custom log directory as argument
$logDirArg = $argv[1] ?? null;
if ($logDirArg) {
    $logDir = realpath(__DIR__ . '/../' . $logDirArg) . '/';
} else {
    $logDir = __DIR__ . '/../logs/';
}

echo "Scanning logs for Eva picks...\n";
echo "Chat ID: $targetChatId\n";
echo "Bot: $botName\n";
echo "Log dir: $logDir\n\n";

$logFiles = glob($logDir . 'log_*.txt');
sort($logFiles);

if (empty($logFiles)) {
    echo "No log files found in {$logDir}\n";
    exit(1);
}

// {userId: ["YYYY-MM-DD", ...]} — userId can be numeric ID or @username
$picks = [];
$usernamePicks = []; // @username => ["YYYY-MM-DD", ...]
$found = 0;

foreach ($logFiles as $file) {
    echo "Scanning: " . basename($file) . "\n";
    $fh = fopen($file, 'r');
    if (!$fh) continue;
    
    $lastDate = '0000-00-00';
    
    while (($line = fgets($fh)) !== false) {
        $line = rtrim($line, "\r\n");
        
        // Track dates from log entry headers: "2026-05-04 21:01:30;;;init;"
        if (preg_match('/^(\d{4}-\d{2}-\d{2})\s\d{2}:\d{2}:\d{2};/', $line, $dm)) {
            $lastDate = $dm[1];
        }
        
        // === Method 1: JSON API responses ===
        if (strpos($line, '{"ok":true,"result":') === 0) {
            $json = json_decode($line, true);
            if (!$json || empty($json['result'])) continue;
            
            $result = $json['result'];
            $text = $result['text'] ?? '';
            
            if (mb_strpos($text, 'Ева дня сегодня') === false) continue;
            
            // Extract user ID from text_mention entity
            $userId = null;
            foreach (($result['entities'] ?? []) as $entity) {
                if ($entity['type'] === 'text_mention' && !empty($entity['user']['id'])) {
                    $userId = (string)$entity['user']['id'];
                    break;
                }
            }
            
            if (!$userId) continue;
            
            $date = $lastDate;
            if (!empty($result['date'])) {
                $date = date('Y-m-d', $result['date']);
            }
            
            if (!isset($picks[$userId])) $picks[$userId] = [];
            if (!in_array($date, $picks[$userId])) {
                $picks[$userId][] = $date;
                $found++;
                echo "  [JSON] user $userId on $date\n";
            }
            continue;
        }
        
        // === Method 2: SanitizedBeforeSplit lines (actual picks only, contain ' — ' and emoji) ===
        if (strpos($line, 'SanitizedBeforeSplit:') === false) continue;
        if (mb_strpos($line, 'Ева дня сегодня') === false) continue;
        // Skip /eva check responses — real picks have ' — ' (em dash)
        if (mb_strpos($line, ' — ') === false && mb_strpos($line, '—') === false) continue;
        
        $date = $lastDate;
        
        // Try tg://user?id= link
        if (preg_match('/tg:\/\/user\?id=(\d+)/', $line, $m)) {
            $userId = $m[1];
            if (!isset($picks[$userId])) $picks[$userId] = [];
            if (!in_array($date, $picks[$userId])) {
                $picks[$userId][] = $date;
                $found++;
                echo "  [Link] user $userId on $date\n";
            }
            continue;
        }
        
        // Try @username mention (strip @ for storage)
        if (preg_match('/Ева дня сегодня\s.*@(\S+)/', $line, $m)) {
            $username = rtrim($m[1], '.,!?');
            if (!isset($usernamePicks[$username])) $usernamePicks[$username] = [];
            if (!in_array($date, $usernamePicks[$username])) {
                $usernamePicks[$username][] = $date;
                $found++;
                echo "  [@mention] @$username on $date\n";
            }
        }
    }
    fclose($fh);
}

echo "\nFound $found pick(s).\n";
echo "  By user ID: " . count($picks) . " users\n";
echo "  By @username: " . count($usernamePicks) . " usernames\n";

if (empty($picks) && empty($usernamePicks)) {
    echo "\nNo picks found.\n";
    exit(0);
}

// Resolve @usernames to user IDs via database
$db = new Medoo\Medoo([
    'type' => 'mysql',
    'database' => 'ingress_missions',
    'host' => 'localhost',
    'username' => $config['dbUser'],
    'password' => $config['dbPass'],
    'charset' => 'utf8mb4',
    'port' => $config['dbPort'],
    'prefix' => $config['dbPrefix'],
    'option' => [PDO::ATTR_CASE => PDO::CASE_NATURAL]
]);

if (!empty($usernamePicks)) {
    echo "\nResolving @usernames to user IDs...\n";
    $usernames = array_keys($usernamePicks);
    
    // Fetch all users for this bot and match case-insensitively
    $allUsers = $db->select("bot_users", ["user_id", "user_username"], [
        "AND" => [
            "bot_name" => $botName,
            "user_username[!]" => null
        ]
    ]);
    
    $usernameMap = [];
    foreach ($allUsers as $r) {
        if (!empty($r['user_username'])) {
            $usernameMap[strtolower($r['user_username'])] = (string)$r['user_id'];
        }
    }
    
    foreach ($usernamePicks as $username => $dates) {
        $uid = $usernameMap[strtolower($username)] ?? null;
        if ($uid) {
            echo "  @$username => $uid\n";
            if (!isset($picks[$uid])) $picks[$uid] = [];
            $picks[$uid] = array_values(array_unique(array_merge($picks[$uid], $dates)));
        } else {
            echo "  @$username => NOT FOUND (skipped)\n";
        }
    }
}

// Sort dates
foreach ($picks as &$dates) {
    sort($dates);
    $dates = array_values(array_unique($dates));
}
unset($dates);

// Show summary
echo "\nPick counts:\n";
$summary = [];
foreach ($picks as $userId => $dates) {
    $summary[] = ['id' => $userId, 'count' => count($dates), 'last' => max($dates)];
}
usort($summary, fn($a, $b) => $b['count'] - $a['count']);
foreach ($summary as $s) {
    echo "  User {$s['id']}: {$s['count']} times (last: {$s['last']})\n";
}

// Merge with existing data in DB
echo "\nSaving to bot_state (merge mode)...\n";

$stateKey = "eva_picks_" . $targetChatId;
$existing = $db->get("bot_state", "value", ["AND" => ["bot_name" => $botName, "state" => $stateKey]]);

if ($existing) {
    echo "State key exists. Merging...\n";
    $existingPicks = json_decode($existing, true) ?: [];
    foreach ($picks as $uid => $dates) {
        if (!isset($existingPicks[$uid]) || !is_array($existingPicks[$uid])) {
            $existingPicks[$uid] = [];
        }
        $existingPicks[$uid] = array_values(array_unique(array_merge($existingPicks[$uid], $dates)));
        sort($existingPicks[$uid]);
    }
    $picks = $existingPicks;
    $db->update("bot_state", ["value" => json_encode($picks)], ["AND" => ["bot_name" => $botName, "state" => $stateKey]]);
} else {
    $db->insert("bot_state", ["bot_name" => $botName, "state" => $stateKey, "value" => json_encode($picks)]);
}

$totalPicks = 0;
foreach ($picks as $d) $totalPicks += count($d);
echo "Done! Saved " . count($picks) . " users, $totalPicks total picks.\n";
