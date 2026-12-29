<?php
/**
 * Log Viewer Backend API
 * Handles authentication and log file scanning / parsing.
 */

// Even when the host displays PHP errors, never send paths or stack traces to the viewer.
ini_set('display_errors', '0');
set_exception_handler(static function (Throwable $error): void {
    error_log('Log viewer: '.get_class($error).' in '.basename($error->getFile()).':'.$error->getLine());
    sendError('Log viewer is temporarily unavailable. Please try again later.', 503);
});

if (session_status() === PHP_SESSION_NONE) {
    session_name('engine_log_viewer');
    session_start([
        'use_strict_mode' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
        'cookie_secure' => !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['', 'off'], true),
    ]);
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// The viewer shares the application's immutable instance configuration.
require_once dirname(__DIR__).'/Helpers/RuntimeConfig.php';
require_once dirname(__DIR__).'/Helpers/LoginThrottle.php';
$config=\kirde\KobametalBot\Helpers\RuntimeConfig::shared();
$savedPassword=$config['logViewerPassword']??null;
$authKey=isset($config['instanceId'])?'log_viewer_auth_'.hash('sha256',$config['instanceId']):'log_viewer_auth';

// Helper for JSON error responses
function sendError($message, $code = 400) {
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
}

// Check if request is authenticated
function isAuthenticated() {
    global $authKey;
    return isset($_SESSION[$authKey]) && $_SESSION[$authKey] === true;
}

if (!is_string($savedPassword) || $savedPassword==='') { sendError('Log viewer is not configured',503); }
$action = $_GET['action'] ?? '';

// Unauthenticated actions: login and status check
if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendError('Method not allowed', 405);
    }
    
    // Read JSON payload
    $rawInput = file_get_contents('php://input');
    $payload = json_decode($rawInput, true);
    $password = $payload['password'] ?? '';
    
    if (!is_string($password) || $password === '') {
        sendError('Password is required');
    }
    
    $throttle = new \kirde\KobametalBot\Helpers\LoginThrottle(
        \kirde\KobametalBot\Helpers\RuntimeConfig::sharedPath('data', $config).'/log-viewer-logins.json'
    );
    $result = $throttle->attempt($_SERVER['REMOTE_ADDR'] ?? '', hash_equals($savedPassword, $password));
    if ($result === null) {
        sendError('Too many attempts. Try again in 15 minutes.', 429);
    }
    if ($result) {
        session_regenerate_id(true);
        $_SESSION[$authKey] = true;
        echo json_encode(['success' => true]);
        exit;
    } else {
        sendError('Incorrect password', 401);
    }
}

if ($action === 'status') {
    echo json_encode(['authenticated' => isAuthenticated()]);
    exit;
}

// Authentication guard for all other actions
if (!isAuthenticated()) {
    sendError('Unauthorized', 401);
}

if ($action === 'logout') {
    $_SESSION[$authKey] = false;
    // Do not destroy authentication belonging to another bot instance.
    echo json_encode(['success' => true]);
    exit;
}

// Action: init - scan log directory
if ($action === 'init') {
    $logDir = \kirde\KobametalBot\Helpers\RuntimeConfig::sharedPath('logs', $config);
    $logTypes = [];
    $availableLogs = [];
    
    if (is_dir($logDir)) {
        $files = scandir($logDir);
        foreach ($files as $file) {
            // Match file pattern: {type}_{year}-{month}.txt or {type}Log_{year}-{month}.txt
            if (preg_match('/^([a-zA-Z0-9_-]+)_(\d{4}-\d{2})\.txt$/', $file, $matches)) {
                $type = $matches[1];
                $month = $matches[2];
                
                if (!in_array($type, $logTypes)) {
                    $logTypes[] = $type;
                }
                
                if (!isset($availableLogs[$type])) {
                    $availableLogs[$type] = [];
                }
                $availableLogs[$type][] = $month;
            }
        }
    }
    
    // Sort months in descending order (latest first) for each type
    foreach ($availableLogs as $type => &$months) {
        rsort($months);
    }
    
    // Sort types alphabetically, but put main 'log' first if it exists
    sort($logTypes);
    if (($key = array_search('log', $logTypes)) !== false) {
        unset($logTypes[$key]);
        array_unshift($logTypes, 'log');
    }
    
    echo json_encode([
        'authenticated' => true,
        'logTypes' => $logTypes,
        'availableLogs' => $availableLogs
    ]);
    exit;
}

// Action: get_entries - read and parse log file
if ($action === 'get_entries') {
    $type = $_GET['type'] ?? '';
    $month = $_GET['month'] ?? '';
    $search = $_GET['search'] ?? '';
    $level = $_GET['level'] ?? '';
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
    
    if (empty($type) || empty($month)) {
        sendError('Log type and month are required');
    }
    
    // Validate arguments to prevent directory traversal
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $type) || !preg_match('/^\d{4}-\d{2}$/', $month)) {
        sendError('Invalid log type or month format');
    }
    
    $logFilePath = \kirde\KobametalBot\Helpers\RuntimeConfig::sharedPath('logs', $config)."/{$type}_{$month}.txt";
    
    if (!file_exists($logFilePath)) {
        sendError('Log file not found', 404);
    }
    
    // Keep only timestamps and file offsets while sorting. A month of full
    // provider responses can be much larger than the PHP memory limit.
    $handle = fopen($logFilePath, 'rb');
    if (!$handle) { sendError('Unable to read log file', 500); }
    $keys = [];
    if ($type === 'instaLog') {
        require_once dirname(__DIR__).'/Instagram.php';
        $keys = \kirde\KobametalBot\Instagram::configuredApiKeys($config);
    }
    $filtered = $level !== '' || $search !== '';
    $timestamps = [];
    foreach (readLogEntries($handle, !$filtered) as $position => $raw) {
        if ($filtered) {
            $entry = parseEntry($raw, $type, $keys);
            if ($level !== '' && $entry['badge'] !== $level) { continue; }
            if ($search !== '' && mb_stripos($entry['timestamp'], $search) === false
                && mb_stripos($entry['title'], $search) === false
                && mb_stripos($entry['subtitle'], $search) === false
                && mb_stripos($entry['content'], $search) === false) {
                continue;
            }
        }
        $timestamps[$position] = $raw['timestamp'];
    }
    arsort($timestamps, SORT_STRING);
    $total = count($timestamps);
    // Encode one row at a time as even a single page can contain large bodies.
    echo '{"entries":[';
    $separator = '';
    foreach (array_slice($timestamps, ($page - 1) * $limit, $limit, true) as $position => $timestamp) {
        if (fseek($handle, $position) !== 0) { continue; }
        $raw = readLogEntries($handle)->current();
        if (($raw['timestamp'] ?? null) !== $timestamp) { continue; }
        echo $separator, json_encode(parseEntry($raw, $type, $keys), JSON_INVALID_UTF8_SUBSTITUTE);
        $separator = ',';
    }
    fclose($handle);
    echo '],"total":', $total, ',"page":', $page, ',"limit":', $limit, '}';
    exit;
}

sendError('Invalid action');

function readLogEntries($handle, bool $headersOnly = false): Generator {
    $entry = null;
    while (($line = fgets($handle)) !== false) {
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2});/', $line, $matches)) {
            if ($entry !== null) { yield $position => $entry; }
            $position = ftell($handle) - strlen($line);
            $entry = [
                'timestamp' => $matches[1],
                'header_meta' => $headersOnly ? '' : rtrim(substr($line, 20), ";\r\n"),
                'content_lines' => [],
            ];
        } elseif ($entry !== null && !$headersOnly) {
            $entry['content_lines'][] = $line;
        }
    }
    if ($entry !== null) { yield $position => $entry; }
}

function metadataAttemptEntry(string $timestamp, array $attempt, array $keys): array {
    $http = (int)($attempt['http_status'] ?? 0);
    $curl = (int)($attempt['curl_error'] ?? 0);
    $hasBody = is_string($attempt['response_body'] ?? null);
    $transport = !$hasBody && ($curl || !$http || is_string($attempt['transport_error'] ?? null));
    $success = !$transport && ($attempt['success'] ?? false) === true;
    $outcome = $transport ? 'Transport error' : ($success ? 'Success' : 'Error');
    $kind = match ($attempt['attempt_type'] ?? '') {
        'rotation' => 'Key rotation',
        'same_key_retry' => 'Same-key retry',
        default => 'Initial request',
    };
    $number = (int)($attempt['attempt_number'] ?? 1);
    $slot = (int)($attempt['key_slot'] ?? 0);
    if ($hasBody) {
        $label = 'RapidAPI response';
        $body = $attempt['response_body'];
    } elseif ($transport) {
        $label = 'Transport error';
        $body = is_string($attempt['transport_error'] ?? null) && $attempt['transport_error'] !== ''
            ? $attempt['transport_error'] : ($curl ? "cURL error $curl" : 'No response received.');
    } else {
        $label = 'Attempt summary';
        $body = 'No response body was recorded for this attempt.';
    }
    // Never return the raw event header. It also contains the provider body.
    return [
        'timestamp' => $timestamp,
        'title' => 'RapidAPI · '.($http ? "HTTP $http · " : '').$outcome,
        'subtitle' => "$kind · Attempt #$number".($slot ? " · Key #$slot" : ''),
        'badge' => $success ? 'success' : 'error',
        'details' => array_filter([
            'Bot' => $attempt['bot_name'] ?? null,
            'Lookup ID' => $attempt['lookup_id'] ?? null,
            'Limit' => $attempt['limit'] ?? null,
            'Error code' => $attempt['error_code'] ?? null,
        ]),
        'response_label' => $label,
        'content' => \kirde\KobametalBot\Helpers\RapidApiLog::redact($body, $keys),
    ];
}

/**
 * Parses a raw log entry structure into a detailed presentation item
 */
function parseEntry($rawEntry, $logType, array $keys = []) {
    $timestamp = $rawEntry['timestamp'];
    $headerMeta = $rawEntry['header_meta'];
    $content = implode('', $rawEntry['content_lines']);
    if ($logType === 'instaLog') {
        $attempt = json_decode($headerMeta, true);
        if (($attempt['event'] ?? null) === 'rapidapi_metadata_attempt') {
            return metadataAttemptEntry($timestamp, $attempt, $keys);
        }
        $headerMeta = \kirde\KobametalBot\Helpers\RapidApiLog::redact($headerMeta, $keys);
        $content = \kirde\KobametalBot\Helpers\RapidApiLog::redact($content, $keys);
    }
    $contentTrimmed = trim($content);
    
    $title = '';
    $subtitle = '';
    $badge = 'info';
    $details = [];
    
    // Detect basic details from headerMeta for generic or system log files
    if ($logType === 'log') {
        // HeaderMeta format: userId;username;functionName
        $metaParts = explode(';', $headerMeta);
        $userId = $metaParts[0] ?? '';
        $username = $metaParts[1] ?? '';
        $functionName = $metaParts[2] ?? '';
        
        if (!empty($userId)) $details['User ID'] = $userId;
        if (!empty($username)) $details['Username'] = '@' . $username;
        if (!empty($functionName)) {
            $details['Function'] = $functionName;
            $subtitle = "Action: $functionName";
        }
        
        // Context parsing
        if (strpos($contentTrimmed, '{"update_id"') === 0) {
            $update = json_decode($contentTrimmed, true);
            if ($update) {
                $msg = $update['message'] ?? $update['edited_message'] ?? $update['channel_post'] ?? [];
                if (!empty($msg)) {
                    $sender = $msg['from']['username'] ?? $msg['from']['first_name'] ?? 'User';
                    $text = $msg['text'] ?? $msg['caption'] ?? '';
                    $chatTitle = $msg['chat']['title'] ?? '';
                    $chatType = $msg['chat']['type'] ?? '';
                    
                    $details['Update Type'] = 'Message Received';
                    $details['Sender'] = $sender;
                    if ($chatTitle) $details['Chat'] = $chatTitle;
                    if ($text) $details['Message Text'] = $text;
                    
                    $chatName = $chatTitle ? "'$chatTitle'" : ($chatType === 'private' ? 'Private' : 'Chat');
                    $title = "Message in $chatName from @$sender: " . mb_strimwidth($text, 0, 40, '...');
                } else if (isset($update['callback_query'])) {
                    $cb = $update['callback_query'];
                    $sender = $cb['from']['username'] ?? $cb['from']['first_name'] ?? 'User';
                    $data = $cb['data'] ?? '';
                    
                    $details['Update Type'] = 'Callback Query';
                    $details['Sender'] = $sender;
                    $details['Callback Data'] = $data;
                    
                    $title = "Button click from @$sender: $data";
                } else {
                    $title = "Incoming Update (ID: " . ($update['update_id'] ?? 'unknown') . ")";
                }
            }
        } elseif (preg_match('/^Array\s*\(\s*\[update_id\]\s*=>/i', $contentTrimmed)) {
            // Check for printed Array format of Telegram Updates
            $title = "Incoming Update Dump";
            // Extract from print_r format
            if (preg_match('/\[username\]\s*=>\s*(\S+)/', $contentTrimmed, $mUser)) {
                $details['Sender'] = $mUser[1];
            }
            if (preg_match('/\[text\]\s*=>\s*([^\n]+)/', $contentTrimmed, $mText)) {
                $details['Message Text'] = trim($mText[1]);
            }
            if (preg_match('/\[title\]\s*=>\s*([^\n]+)/', $contentTrimmed, $mTitle)) {
                $details['Chat'] = trim($mTitle[1]);
            }
            
            if (isset($details['Sender'])) {
                $chatLabel = isset($details['Chat']) ? "in '{$details['Chat']}'" : "Private";
                $textLabel = isset($details['Message Text']) ? ": " . mb_strimwidth($details['Message Text'], 0, 40, '...') : '';
                $title = "Message $chatLabel from @{$details['Sender']}{$textLabel}";
            }
        } elseif (strpos($contentTrimmed, 'Request: ') === 0) {
            // Extract request details
            $title = "API Request";
            if (preg_match('/Request:\s*(\S+)/', $contentTrimmed, $mReq)) {
                $url = $mReq[1];
                $method = basename($url);
                $title = "Outgoing Request: $method";
                $details['Endpoint'] = $method;
            }
            if (preg_match('/Payload:\s*([^\n]+)/', $contentTrimmed, $mPayload)) {
                $details['Payload Preview'] = mb_strimwidth(trim($mPayload[1]), 0, 100, '...');
            }
        } elseif (strpos($contentTrimmed, 'Response: ') === 0) {
            $title = "API Response";
            $resJson = substr($contentTrimmed, 10);
            $res = json_decode($resJson, true);
            if ($res) {
                $ok = $res['ok'] ?? false;
                $badge = $ok ? 'success' : 'error';
                if ($ok) {
                    $title = "API Response: OK";
                } else {
                    $title = "API Response Error: " . ($res['description'] ?? 'Unknown');
                    $details['Error Description'] = $res['description'] ?? 'Unknown';
                    $details['Error Code'] = $res['error_code'] ?? 'Unknown';
                }
            }
        } elseif (stripos($contentTrimmed, 'failed') !== false || stripos($contentTrimmed, 'error') !== false) {
            $badge = 'error';
            $title = mb_strimwidth(strtok($contentTrimmed, "\n"), 0, 60, '...');
        } elseif (stripos($contentTrimmed, 'success') !== false || stripos($contentTrimmed, 'successfully') !== false) {
            $badge = 'success';
            $title = mb_strimwidth(strtok($contentTrimmed, "\n"), 0, 60, '...');
        }
    } 
    elseif ($logType === 'instaLog') {
        // HeaderMeta or content may have post data
        if (preg_match('/Array\s*\(\s*\[success\]\s*=>\s*1/i', $contentTrimmed)) {
            $badge = 'success';
            $title = "Instagram Post Processed";
            
            if (preg_match('/\[src_url\]\s*=>\s*(\S+)/', $contentTrimmed, $mUrl)) {
                $details['Post URL'] = $mUrl[1];
            }
            if (preg_match('/\[username\]\s*=>\s*(\S+)/', $contentTrimmed, $mAuthor)) {
                $details['Author'] = '@' . $mAuthor[1];
            }
            if (preg_match('/\[title\]\s*=>\s*([^\n]+)/', $contentTrimmed, $mTitle)) {
                $details['Caption'] = trim($mTitle[1]);
            }
            if (preg_match('/\[link\]\s*=>\s*(\S+)/', $contentTrimmed, $mDownload)) {
                $details['Download Link'] = $mDownload[1];
            }
            
            $authorLabel = isset($details['Author']) ? " by {$details['Author']}" : '';
            $captionLabel = isset($details['Caption']) ? ': "' . mb_strimwidth($details['Caption'], 0, 40, '...') . '"' : '';
            $title = "Instagram Log{$authorLabel}{$captionLabel}";
        } else {
            // Check for progress statements
            $title = !empty($headerMeta) ? $headerMeta : mb_strimwidth(strtok($contentTrimmed, "\n"), 0, 60, '...');
            if (stripos($title, 'failed') !== false || stripos($title, 'error') !== false) {
                $badge = 'error';
            } elseif (stripos($title, 'got JSON') !== false || stripos($title, 'HTTP 0') !== false) {
                $badge = 'warning';
            }
        }
    }
    elseif ($logType === 'gptLog' || $logType === 'geminiLog') {
        $title = ($logType === 'gptLog' ? 'ChatGPT' : 'Gemini') . " Interaction";
        // Check if there is prompt details
        if (preg_match('/\[text\]\s*=>\s*([^\n]+)/', $contentTrimmed, $mPrompt)) {
            $details['Prompt'] = trim($mPrompt[1]);
            $title = ($logType === 'gptLog' ? 'ChatGPT: ' : 'Gemini: ') . mb_strimwidth(trim($mPrompt[1]), 0, 50, '...');
        } elseif (preg_match('/\[prompt\]\s*=>\s*([^\n]+)/', $contentTrimmed, $mPrompt)) {
            $details['Prompt'] = trim($mPrompt[1]);
            $title = ($logType === 'gptLog' ? 'ChatGPT: ' : 'Gemini: ') . mb_strimwidth(trim($mPrompt[1]), 0, 50, '...');
        }
        
        if (stripos($contentTrimmed, 'error') !== false || stripos($contentTrimmed, 'failed') !== false) {
            $badge = 'error';
        }
    }
    elseif ($logType === 'spotifyLog') {
        $title = "Spotify Download Log";
        if (preg_match('/\[artist\]\s*=>\s*([^\n]+)/', $contentTrimmed, $mArtist) && preg_match('/\[title\]\s*=>\s*([^\n]+)/', $contentTrimmed, $mTitle)) {
            $artist = trim($mArtist[1]);
            $song = trim($mTitle[1]);
            $title = "Spotify: $artist - $song";
            $details['Artist'] = $artist;
            $details['Song'] = $song;
            $badge = 'success';
        }
    }
    
    // Fallback title creation
    if (empty($title)) {
        if (!empty($headerMeta)) {
            $title = mb_strimwidth($headerMeta, 0, 60, '...');
        } else {
            $firstLine = strtok($contentTrimmed, "\n");
            $title = mb_strimwidth($firstLine, 0, 60, '...');
        }
    }
    if (empty($title)) {
        $title = "Log Entry (" . date('H:i:s', strtotime($timestamp)) . ")";
    }
    
    // Scan content for error cues if badge is still info
    if ($badge === 'info') {
        if (stripos($contentTrimmed, 'failed') !== false || stripos($contentTrimmed, 'error') !== false || stripos($contentTrimmed, 'exception') !== false) {
            $badge = 'error';
        } elseif (stripos($contentTrimmed, 'retry') !== false || stripos($contentTrimmed, 'warning') !== false) {
            $badge = 'warning';
        } elseif (stripos($contentTrimmed, 'successfully') !== false || stripos($contentTrimmed, 'success') !== false || stripos($contentTrimmed, 'done') !== false) {
            $badge = 'success';
        }
    }
    
    return [
        'timestamp' => $timestamp,
        'title' => $title,
        'subtitle' => $subtitle,
        'badge' => $badge,
        'details' => $details,
        'content' => $contentTrimmed,
        'raw_meta' => $headerMeta
    ];
}
