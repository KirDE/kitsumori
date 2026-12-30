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

use kirde\KobametalBot\Helpers\{LogArchive, LogPreview, PlatformConfig, RapidApiLog, RuntimeConfig};

// Use the same configuration snapshot for authorization and the bot selector.
require_once dirname(__DIR__).'/Helpers/RuntimeConfig.php';
require_once dirname(__DIR__).'/Helpers/PlatformConfig.php';
require_once dirname(__DIR__).'/Helpers/LoginThrottle.php';
$platform = PlatformConfig::readFile(RuntimeConfig::registryFile());
$config = RuntimeConfig::shared($platform);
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

// Release the session lock before scanning: navigation can cancel a slow search.
session_write_close();
header('Cache-Control: no-store');
require_once dirname(__DIR__).'/Helpers/LogArchive.php';

$type = queryText('type');
$archive = new LogArchive(RuntimeConfig::sharedPath('logs', $config), $type, queryText('bot'));
if ($action === 'init') {
    $bots = [];
    foreach ($platform['bots'] ?? [$platform] as $definition) {
        if (is_array($definition) && (isset($definition['storageBotName']) || isset($definition['botName']))) {
            $bots[] = RuntimeConfig::botName($definition);
        }
    }
    natcasesort($bots);
    echo json_encode(['authenticated'=>true, 'bots'=>array_values(array_unique($bots))] + $archive->catalogue());
    exit;
}
if (!in_array($action, ['get_entries', 'entry', 'download'], true)) {
    sendError('Invalid action');
}
require_once dirname(__DIR__).'/Helpers/LogPreview.php';
$month = queryText('month');
$sources = $archive->sources($month);
if (!$sources) {
    sendError('Log file not found', 404);
}
$keys = [];
if ($type === 'instaLog') {
    require_once dirname(__DIR__).'/Instagram.php';
    $keys = \kirde\KobametalBot\Instagram::configuredApiKeys($config);
} elseif ($type === 'spotifyLog') {
    require_once dirname(__DIR__).'/Helpers/RapidApiLog.php';
    $keys = [$config['rapidApiSpotifyKey'] ?? ''];
}

if ($action !== 'get_entries') {
    [$position, $digest] = array_pad(explode('.', queryText('id'), 2), 2, '');
    $raw = $archive->read($sources, $position, $digest);
    if (!$raw) {
        sendError('This entry changed. Refresh the archive.', 404);
    }
    $entry = parseEntry($raw, $type, $keys);
    unset($raw);
    if ($action === 'download') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="'.$type.'-'.strtr($entry['timestamp'], ' :', '--').'.txt"');
        echo $entry['content'];
        exit;
    }
    $part = LogArchive::part($entry['content'], (int)queryText('part'));
    if (!$part) {
        sendError('Part out of range', 404);
    }
    if ($part['part'] === 0 && $type === 'instaLog') {
        $part['media'] = LogPreview::media($entry['content']);
    }
    if ($part['part'] === 0 && $type === 'spotifyLog' && isset($entry['details']['Track ID'])) {
        $part['media'] = [['label'=>'Track', 'links'=>[[
            'label'=>'Open in Spotify', 'url'=>'https://open.spotify.com/track/'.$entry['details']['Track ID'],
        ]]]];
    }
    echo json_encode($part, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$search = trim(queryText('search'));
$level = queryText('level');
$page = max(1, (int)queryText('page'));
$limit = min(100, max(1, (int)($_GET['limit'] ?? 25)));
$timestamps = [];
foreach ($archive->index($sources) as $position=>$timestamp) {
    if ($level !== '' || $search !== '') {
        $raw = $archive->read($sources, $position);
        if (!$raw) { continue; }
        $entry = parseEntry($raw, $type, $keys, $archive, $sources);
        unset($raw);
        $matches = ($level === '' || $entry['badge'] === $level) && matchesSearch($entry, $search);
        unset($entry);
        if (!$matches) { continue; }
    }
    $timestamps[$position] = $timestamp;
}
// Stable sort preserves filename and byte order for equal timestamps across pages.
arsort($timestamps, SORT_STRING);
$total = count($timestamps);
$page = min($page, max(1, (int)ceil($total / $limit)));
$entries = [];
foreach (array_slice($timestamps, ($page - 1) * $limit, $limit, true) as $position=>$timestamp) {
    $raw = $archive->read($sources, $position);
    if (($raw['timestamp'] ?? null) !== $timestamp) { continue; }
    $entry = parseEntry($raw, $type, $keys, $archive, $sources);
    $entry['id'] = $raw['id'];
    $entry['bytes'] = strlen($entry['content']);
    unset($raw, $entry['content']);
    $entries[] = $entry;
}
$bots = array_filter($archive->owners(), fn(string $name) => visibleOwner($name, $keys) !== null);
natcasesort($bots);
$bots = array_values($bots);
echo json_encode(compact('entries', 'total', 'page', 'limit', 'bots'), JSON_INVALID_UTF8_SUBSTITUTE);
exit;

function visibleOwner(?string $name, array $keys): ?string
{
    if ($name !== null && $keys && RapidApiLog::redact($name, $keys) !== $name) {
        return null;
    }
    return $name;
}

function queryText(string $key): string {
    $value = $_GET[$key] ?? '';
    if (!is_string($value)) { sendError('Invalid query'); }
    return $value;
}

function matchesSearch(array $entry, string $search): bool {
    if ($search === '') { return true; }
    foreach ([$entry['timestamp'], $entry['title'], $entry['subtitle'], $entry['content'],
        ...array_values($entry['details']), ...array_values($entry['preview'])] as $text) {
        if (mb_stripos($text, $search) !== false) { return true; }
    }
    return false;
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
            'Lookup ID' => $attempt['lookup_id'] ?? null,
            'Limit' => $attempt['limit'] ?? null,
            'Error code' => $attempt['error_code'] ?? null,
        ]),
        'response_label' => $label,
        'content' => \kirde\KobametalBot\Helpers\RapidApiLog::redact($body, $keys),
    ];
}

function parseEntry(array $raw, string $type, array $keys, ?LogArchive $archive = null, array $sources = []): array
{
    $header = $raw['header'];
    $body = $raw['body'];
    $timestamp = $raw['timestamp'];
    $entry = [];
    if ($type === 'gptLog' && preg_match('/^\[(request|response) ([a-f0-9]{24})\] /', $header, $tag)) {
        $header = substr($header, strlen($tag[0]));
    }
    if ($type === 'instaLog') {
        // A provider event is a small envelope around a potentially huge JSON string.
        if (str_starts_with($header, '{') && str_contains($header, 'rapidapi_metadata_attempt')) {
            $attempt = json_decode($header, true, 32, JSON_BIGINT_AS_STRING);
            if (($attempt['event'] ?? null) === 'rapidapi_metadata_attempt') {
                $entry = metadataAttemptEntry($timestamp, $attempt, $keys);
            }
            unset($attempt);
        }
        if (!$entry) {
            $header = RapidApiLog::redact($header, $keys);
            $body = RapidApiLog::redact($body, $keys);
        }
    }

    if (!$entry) {
        $content = $header.($body !== '' && $header !== '' ? "\n" : '').$body;
        $details = [];
        if ($type === 'log' && str_contains($header, ';') && !str_starts_with(ltrim($header), '{')) {
            [$user, $username, $function] = array_pad(explode(';', $header, 4), 3, '');
            $details = array_filter(['User ID'=>$user,
                'Username'=>$username !== '' ? '@'.$username : '', 'Function'=>$function]);
            $content = $body;
        } elseif ($type === 'instaLog' && $body !== '' && !preg_match('/^\s*(?:Array|[{\[])/', $header)) {
            $content = $body;
        }
        if ($type === 'spotifyLog') {
            // Older provider dumps may still contain credentials and signed URLs.
            $content = RapidApiLog::redact($content, $keys);
            $header = $content;
        }
        $entry = compact('timestamp', 'details', 'content');
        if ($type === 'log') {
            $entry += telegramSummary($content);
            $entry['subtitle'] = $details['Function'] ?? '';
        }
    }

    $known = LogPreview::summarize($type, $entry['content']);
    if (($tag[1] ?? '') === 'response' && $archive && !isset($known['preview']['Question'])) {
        $input = $archive->question($sources, $raw, $tag[2]);
        if ($input !== null) {
            $question = LogPreview::summarize($type, $input)['preview']['Question'] ?? '';
            if ($question !== '') {
                $known['preview'] = ['Question'=>$question] + ($known['preview'] ?? []);
            }
        }
    }
    $entry['details'] += $known['details'] ?? [];
    $entry['bot'] = visibleOwner($raw['bot'], $keys);
    if ($entry['bot'] !== null) {
        $entry['details'] = ['Bot'=>$entry['bot']] + $entry['details'];
    }
    if (isset($entry['response_label']) && !empty($known['subtitle'])) {
        $entry['subtitle'] .= ' · '.$known['subtitle'];
    }
    $entry += $known;
    $line = trim(substr($header ?: $entry['content'], 0, 512));
    if (!$known && in_array($type, ['gptLog', 'geminiLog', 'qwenLog', 'instaLog', 'spotifyLog'], true)
        && preg_match('/^(?:Array|[\[{]|data:|[a-z0-9+\/=]{100})/i', $line)) {
        $line = 'Unrecognized or large record';
    }
    $entry += ['title'=>$line ?: 'Log entry', 'subtitle'=>'', 'preview'=>[]];
    if (!isset($entry['badge'])) {
        $text = $line.' '.substr($entry['content'], 0, 4096);
        $entry['badge'] = match (true) {
            (bool)preg_match('/failed|error|exception/i', $text) => 'error',
            (bool)preg_match('/retry|warning|HTTP 0|got JSON/i', $text) => 'warning',
            (bool)preg_match('/success|done/i', $text) => 'success',
            default => 'info',
        };
    }
    foreach (['title'=>160, 'subtitle'=>250] as $field=>$limit) {
        $entry[$field] = clipText($entry[$field], $limit);
    }
    foreach ($entry['details'] as $label=>$value) {
        $value = clipText($value, 240);
        $entry['details'][$label] = $type === 'instaLog' ? RapidApiLog::redact($value, $keys) : $value;
    }
    return $entry;
}

function clipText(mixed $value, int $limit): string
{
    if (!is_scalar($value)) { return ''; }
    $value = (string)$value;
    $text = mb_substr($value, 0, $limit);
    return strlen($value) > strlen($text) ? $text.'…' : $text;
}

function telegramSummary(string $content): array
{
    $text = trim($content);
    $response = str_starts_with($text, 'Response: ');
    if (str_starts_with($text, 'Request: ')) {
        $url = preg_split('/\s+/', substr($text, 9, 500), 2)[0];
        return ['title'=>'Outgoing request · '.basename((string)parse_url($url, PHP_URL_PATH))];
    }
    if ($response) { $text = substr($text, 10); }
    $data = strlen($text) <= 524288 && str_starts_with($text, '{')
        ? json_decode($text, true, 64, JSON_BIGINT_AS_STRING) : null;
    if (isset($data['ok'])) {
        return ['title'=>$data['ok'] ? 'API response · OK' : 'API error · '.clipText($data['description'] ?? '', 140),
            'badge'=>$data['ok'] ? 'success' : 'error'];
    }
    $callback = $data['callback_query'] ?? null;
    $msg = $data['message'] ?? $data['edited_message'] ?? $data['channel_post'] ?? $callback['message'] ?? [];
    $sender = $callback['from'] ?? $msg['from'] ?? [];
    $name = $sender['username'] ?? $sender['first_name'] ?? '';
    $chat = $msg['chat']['title'] ?? $msg['chat']['type'] ?? '';
    $message = $callback['data'] ?? $msg['text'] ?? $msg['caption'] ?? '';
    if (str_starts_with($text, 'Array')) {
        preg_match('/\[username\]\s*=>\s*([^\r\n]+)/', $text, $user);
        preg_match('/\[title\]\s*=>\s*([^\r\n]+)/', $text, $title);
        preg_match('/\[(?:text|caption)\]\s*=>\s*([^\r\n]+)/', $text, $body);
        $name = $user[1] ?? '';
        $chat = $title[1] ?? '';
        $message = $body[1] ?? '';
    }
    if (!$msg && !$callback && !$message && !$name) {
        return ['title'=>clipText($text, 130) ?: 'Telegram update'];
    }
    $label = $callback ? 'Button click' : (isset($data['edited_message']) ? 'Edited message' : 'Message');
    return [
        'title'=>implode(' · ', array_filter([$label, clipText($name, 60), clipText($chat, 60)])),
        'preview'=>[$callback ? 'Callback' : 'Message'=>clipText($message, 2000)],
    ];
}
