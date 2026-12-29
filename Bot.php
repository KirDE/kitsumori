<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';
require_once __DIR__.'/Helpers/CommandReply.php';

// Unicode characters: http://apps.timwhitlock.info/emoji/tables/unicode

use CURLFile;
use kirde\KobametalBot\Helpers\CacheHelper;
use kirde\KobametalBot\Helpers\OriginalMediaRepository;
use kirde\KobametalBot\Helpers\StringsHelper;
use Medoo\Medoo;
use PDO;

set_time_limit (600);
ignore_user_abort(true);

// Class object for Telegram Bot
class Bot
{
    const OFFLINE = false;
    const IMAGE_LIMIT = 30;
    private const LONG_RESPONSE_CACHE_TTL = 86400;
    // The deployed rich transport can acknowledge a large payload while
    // silently returning only its prefix. Keep individual HTML/Markdown
    // payloads small; sendRichTextParts delivers every resulting chunk.
    private const RICH_MESSAGE_CHARACTER_LIMIT = 15000;
    private const LONG_RESPONSE_LINES_PER_PAGE = 200;
    private const LOCAL_FILE_READY_TIMEOUT_MS = 180000;
    private const IMAGE_READY_TIMEOUT_MS = 2000;
    /** Files read into memory; the same limit as Telegram's cloud Bot API. */
    public const DOWNLOAD_MAX_BYTES = 20 * 1024 * 1024;
    private const LOCAL_FILE_READY_POLL_MICROSECONDS = 250000;

    /** Service event types that should be excluded from user stats and streak detection */
    const SERVICE_EVENT_TYPES = [
        'new_chat_members', 'left_chat_member',
        'pinned_message',
        'new_chat_title', 'new_chat_photo', 'delete_chat_photo',
        'chat_created', 'chat_migrated',
        'forum_topic_created', 'forum_topic_edited', 'forum_topic_action',
        'video_chat_started', 'video_chat_ended', 'video_chat_participants_invited',
        'write_access_allowed', 'chat_background_set',
        'successful_payment', 'invoice', 'web_app_data', 'proximity_alert',
        'boost_added',
    ];

    public $botName;
    public $botApiToken;
    public $urlBase;
    public $messageId;
    public $chatId;
    public $userId;
    public $userName;
    public $settings = array();
    public $functions = array('ai', 'chat', 'settings', 'image', 'song', 'music', 'game', 'psycho', 'summary', 'translate', 'user', 'question', 'admin', 'wallet', 'image_edit', 'eva', 'q', 'c', 'meme'); // Added new modules keys
    public $db;
	public $function;
	public $adminIds = [];
    public IncomingMessage $incomingMessage;
    public ChatActions $chatActions;

    /** @var \kirde\KobametalBot\Modules\Module[] */
    private $modules = [];
    private $config;
    private bool $processingEditedMessage = false;
    private ?OriginalMediaRepository $originalMediaRepository = null;

    public function __construct($testMessage = null, $testChat = null, $testInput = null)
    {
        $this->config = Helpers\RuntimeConfig::load();
        $this->adminIds = Helpers\ChatSettings::superAdmins($this->config);

        $this->function = 'init';
        $this->botName = (string)($this->config['storageBotName'] ?? ('@' . ($this->config['botName'] ?? '')));
        $this->botApiToken = $this->config['botApiToken'];

		$this->urlBase = rtrim($this->config['botApiHost'] ?? 'http://127.0.0.1:8081','/') . '/bot' . $this->botApiToken;
        if(!empty($testMessage) && !empty($testChat) && empty($testInput)) {
            $this->chatId = $testChat;
            $this->sendMessage($testMessage, ['chatId' => $testChat]);
            return true;
        }

        $this->incomingMessage = new IncomingMessage(null, $testInput);
        if (preg_match('~^/code(?:@[A-Za-z0-9_]+)?(?:\s|_|$)~iu', (string)($this->incomingMessage->data['message']['text'] ?? ''))) {
            $this->incomingMessage->dbMessage = '[activation command redacted]';
        }
        $this->log($this->incomingMessage->dataString); // Logging JSON data transmitted by Telegram.
        $this->log(json_decode($this->incomingMessage->dataString, true)); // Logging JSON data transmitted by Telegram.

        // Membership updates have no top-level message. Moderate admissions before
        // message deduplication, greetings, module initialization, or AI work.
        if (Helpers\BotGuard::supports($this->incomingMessage->data)) {
            try {
                $this->db ??= $this->initDatabase();
                $guard = new Helpers\BotGuard(
                    new Helpers\BotGuardRepository($this->db->pdo, (string)$this->config['dbPrefix'], $this->botName),
                    new Helpers\BotGuardApi($this->urlBase),
                    (int)explode(':', $this->botApiToken, 2)[0],
                    $this->chatSettingsRepository(),
                    fn(int $chat,int $message,int $due)=>$this->scheduleMessageCleanup($chat,$message,$due)
                );
                if ($guard->handle($this->incomingMessage->data)) {
                    return;
                }
            } catch (\Throwable $error) {
                // Retry the webhook instead of acknowledging an admission lost to DB/lock failure.
                $this->log('bot_guard_error=' . $error::class);
                http_response_code(503);
                return;
            }
        }

        // Cleanup follows admission moderation, but precedes archive deduplication.
        // Do not consume the update: existing human welcomes must continue.
        if (!$this::OFFLINE && !isset($this->incomingMessage->data['edited_message'])
            && !empty($this->incomingMessage->data['message']['new_chat_members'])) {
            try {
                $this->db ??= $this->initDatabase();
                $cleaner = new Helpers\JoinMessageCleaner($this->chatSettingsRepository(),
                    new Helpers\BotGuardApi($this->urlBase),(int)explode(':',$this->botApiToken,2)[0]);
                $cleaner->handle($this->incomingMessage->data);
            } catch (\Throwable $error) {
                $this->log('join_cleanup_error=' . $error::class);
                http_response_code(503);
                return;
            }
        }

        // Learned moderation runs before storage deduplication, rewards, commands and AI.
        // It has its own durable event ledger, including edits and webhook redeliveries.
        if (!$this::OFFLINE && $this->incomingMessage->type !== 'edited_message' && !empty($this->incomingMessage->data['message'])) {
            try {
                $this->db ??= $this->initDatabase();
                if ($this->antiSpamService()?->handle($this->incomingMessage->data['message'],
                    (int)($this->incomingMessage->data['update_id'] ?? 0),
                    $this->incomingMessage->type === 'edited_message')) { return; }
            } catch (\Throwable $error) {
                $this->log('antispam_error=' . $error::class);
                http_response_code(503);
                return;
            }
        }

        if ($this->incomingMessage->type === 'edited_message') {
            if (empty($this->incomingMessage->data['message'])) {
                return true;
            }

            $this->userId = $this->incomingMessage->data['message']['from']['id'];
            $this->chatId = $this->incomingMessage->data['message']['chat']['id'];
            $this->messageId = $this->incomingMessage->data['message']['message_id'];

            $this->db ??= $this->initDatabase();

            // Get original message text from bot_messages
            $original = $this->db->get("bot_messages", "message", [
                "AND" => [
                    "bot_name" => $this->botName,
                    "chat_id" => $this->chatId,
                    "message_id" => $this->messageId
                ]
            ]);

            $newMessage = $this->incomingMessage->dbMessage;

            // Telegram's local Bot API currently accompanies some reaction
            // changes with an edited_message whose edit_date changed but whose
            // content is byte-for-byte identical. Treat it as a synthetic edit:
            // otherwise a command (or an image-generation prompt) is executed
            // again when somebody reacts to it.
            $latestEdit = $this->db->get("bot_message_edits", "edited_message", [
                "AND" => [
                    "bot_name" => $this->botName,
                    "chat_id" => $this->chatId,
                    "message_id" => $this->messageId
                ],
                "ORDER" => ["id" => "DESC"]
            ]);

            // Telegram may redeliver the same edited_message update. Do not
            // re-run rules or create duplicate history rows for it.
            if ($this->incomingMessage->isUnchangedEdit($original, $latestEdit)) {
                return true;
            }

            // Unchanged reaction-only edits were rejected above. Only real content
            // changes may match learned rules; do this before recording/dispatching edits.
            try {
                if ($this->antiSpamService()?->handle($this->incomingMessage->data['message'],
                    (int)($this->incomingMessage->data['update_id'] ?? 0), true)) { return true; }
            } catch (\Throwable $error) {
                $this->log('antispam_edit_error=' . $error::class);
                http_response_code(503);
                return true;
            }

            $editDate = isset($this->incomingMessage->data['message']['edit_date'])
                ? date('Y-m-d H:i:s', $this->incomingMessage->data['message']['edit_date'])
                : null;

            // Record the edit (full history — each edit = new row)
            // Note: we do NOT update bot_messages.message — the combo check
            // relies on original message content for streak matching
            $this->db->insert("bot_message_edits", [
                "bot_name" => $this->botName,
                "chat_id" => $this->chatId,
                "message_id" => $this->messageId,
                "user_id" => $this->userId,
                "original_message" => $original ?: null,
                "edited_message" => $newMessage,
                "edit_date" => $editDate
            ]);

            // Edits are retained for history, but a command is a one-shot
            // action. Changing its arguments must never execute it again.
            if ($this->incomingMessage->containsBotCommand()) {
                return true;
            }

            $this->processingEditedMessage = true;
            $this->register();
            $this->settings = $this->getSettings($this->userId);
            $this->chatActions = new ChatActions($this);
            $this->registerModules();

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            $this->processPendingDeletions();
            $this->work();
            return true;
        }

        // Reaction updates do not contain a top-level message. Route them
        // before the normal message-only initialization path.
        if ($this->incomingMessage->type === 'message_reaction') {
            $reaction = $this->incomingMessage->data['message_reaction'] ?? [];
            $this->chatId = (int)($reaction['chat']['id'] ?? 0);
            $this->messageId = (int)($reaction['message_id'] ?? 0);
            $this->userId = (int)($reaction['user']['id'] ?? 0);
            $this->userName = (string)($reaction['user']['username'] ?? '');

            if (!$this->chatId || !$this->messageId) {
                return false;
            }

            $this->db ??= $this->initDatabase();
            $this->registerModules();
            $wallet = $this->getModule('wallet');
            if ($wallet instanceof \kirde\KobametalBot\Modules\WalletModule) {
                $wallet->handleReactionUpdate($this->incomingMessage->data);
            }
            return true;
        }

        // Handle callback_query separately — it has no top-level 'message'
        if ($this->incomingMessage->type === 'callback_query') {
            $cbMessage = $this->incomingMessage->data['callback_query']['message'] ?? [];
            $cbFrom = $this->incomingMessage->data['callback_query']['from'] ?? [];
            $this->userId = $cbFrom['id'] ?? 0;
            $this->userName = $cbFrom['username'] ?? '';
            $this->chatId = $cbMessage['chat']['id'] ?? 0;
            $this->messageId = $cbMessage['message_id'] ?? 0;

            $this->db ??= $this->initDatabase();
            $this->register();
            $this->settings = $this->getSettings($this->userId);
            $this->chatActions = new ChatActions($this);
            $this->registerModules();

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            $this->work();
            return true;
        }

		if(empty($this->incomingMessage->data['message'])) {
			return false;
		}

        $this->userId = $this->incomingMessage->data['message']['from']['id']; // Sender ID
        $this->chatId = $this->incomingMessage->data['message']["chat"]['id']; // Chat channel ID
        $this->messageId = $this->incomingMessage->data['message']["message_id"]; // Message ID
        if (isset($this->incomingMessage->data['message']['from']['username'])) {
            $this->userName = $this->incomingMessage->data['message']['from']['username']; // Username
        } else {
            $this->userName = '';
        }
        $command = $this->incomingMessage->data['message'];
        if (($this->messageId === 0 || isset($command['ephemeral_message_id']))
            && preg_match('~^/chatsettings(?:@|\s|_|$)~iu', $command['text'] ?? '')) {
            // A private command has no public history entry. Keep it out of passive
            // handlers and answer before unrelated cleanup or download work.
            $id = $command['ephemeral_message_id'] ?? null;
            if ($this->messageId !== 0 || !is_int($id) || $id <= 0 || !is_int($this->chatId) || $this->chatId >= 0
                || Helpers\CommandReply::ephemeralParameters($command) === null
                || Helpers\CommandRouter::forBot($command['text'], $this->telegramUsername()) === null) {
                return;
            }
            if ($this::OFFLINE) {
                $this->sendInitiatorReply($this->incomingMessage, $this->t('common.maintenance'));
                return;
            }
            $this->db ??= $this->initDatabase();
            if (!$this->claimEphemeralCommand($id)) { return; }
            $this->registerModules();
            if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
            $this->dispatchToModules($command['text']);
            return;
        }
		if($this::OFFLINE) {
			$this->sendMessage($this->t('common.maintenance'));
			exit;
		}

        $this->db ??= $this->initDatabase();
        // check if a message exists
        if (!$this->db->has("bot_messages",
            ["AND" => [
                "bot_name" => $this->botName,
                "chat_id" => $this->incomingMessage->data['message']['chat']['id'],
                "message_id" => $this->incomingMessage->data['message']['message_id']
            ]])) {
            $this->db->insert("bot_messages", [
                "bot_name" => $this->botName,
                "message_id" => $this->incomingMessage->data['message']['message_id'],
                "user_id" => $this->incomingMessage->data['message']['from']['id'],
                "chat_id" => $this->incomingMessage->data['message']['chat']['id'],
                "type" => $this->incomingMessage->type,
                "message" => $this->incomingMessage->dbMessage,
                "sender_tag" => $this->incomingMessage->data['message']['sender_tag'] ?? null,
                "media_group_id" => $this->incomingMessage->data['message']['media_group_id'] ?? null,
                "reply_to_message_id" => $this->incomingMessage->data['message']['reply_to_message']['message_id'] ?? null,
            ]);

        } else {
            // we already had this message, just abort
            exit;
        }

        $this->register(); // Observe first interaction before permissions can create a settings row.
        $this->settings = $this->getSettings($this->userId); // Get sender permissions
        $this->chatActions = new ChatActions($this);
        $this->registerModules();

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $this->processPendingDeletions();
        $this->work(); // Let the baby dance!
        $downloads = $this->getModule('instagram');
        if ($downloads instanceof Modules\InstagramModule) {
            $downloads->processPendingDownloads();
        }
        return true;
    }

    /** Telegram can reuse ephemeral IDs. Remember webhook deliveries for one day, without command text. */
    private function claimEphemeralCommand(int $id): bool
    {
        $update = $this->incomingMessage->data;
        $key = $id . (isset($update['update_id']) ? ':update:' . $update['update_id']
            : ':date:' . ($update['message']['date'] ?? 0));
        $state = "ephemeral_commands_{$this->chatId}_{$this->userId}";
        $ledger = new Helpers\BotGuardRepository($this->db->pdo, $this->getDbPrefix(), $this->botName);
        return $ledger->locked($this->userId, function () use ($key, $state): bool {
            $now = time();
            $seen = json_decode($this->getState($state) ?: '{}', true, 512, JSON_THROW_ON_ERROR);
            $seen = array_filter($seen, static fn(int $at) => $at > $now - 86400);
            if (isset($seen[$key])) { return false; }
            $seen[$key] = $now;
            $this->setState($state, json_encode($seen, JSON_THROW_ON_ERROR));
            return true;
        });
    }

    /** Instance identity is stable; theme can later be assigned per group. */
    public function themeProfile(int|string|null $chatId = null): array
    {
        require_once __DIR__ . '/Helpers/BotProfile.php';
        $chatId = (int)($chatId ?? $this->chatId
            ?? $this->incomingMessage->data['message']['chat']['id']
            ?? $this->incomingMessage->data['callback_query']['message']['chat']['id'] ?? 0);
        $theme = $chatId !== 0 ? ($this->chatSettingsRepository()?->get($chatId)['config']['theme'] ?? null) : null;
        require_once __DIR__.'/Helpers/RuntimePolicy.php';
        return Helpers\BotProfile::resolve(Helpers\RuntimePolicy::forChat($this->config ?? [], $chatId), $theme);
    }

    public function telegramUsername(): string
    {
        return (string)($this->config['botUsername'] ?? $this->config['botName'] ?? ltrim((string)$this->botName,'@'));
    }

    public function memoryResearch(int|string $chatId): ?Helpers\MemoryResearch
    {
        require_once __DIR__.'/Helpers/MemoryResearch.php';
        return Helpers\MemoryResearch::configured($this,$chatId,$this->config??[]);
    }

    public function privateActivationHashes(): array { return $this->config['activationCodeHashes'] ?? []; }

    public function aiAccessAllowed(): bool
    {
        require_once __DIR__ . '/Helpers/ActivationAccess.php';
        $profile=$this->themeProfile();
        $private=!in_array($this->incomingMessage->data['message']['chat']['type']??'', ['group','supergroup'],true);
        return Helpers\ActivationAccess::allows($profile,$private,
            $profile['activation_required'] && $private ? $this->getSetting('access_code') : null);
    }

    public function featureAvailable(string $feature, int|string|null $chatId=null): bool
    {
        if ($feature === 'image_generation') {
            // Availability is based on the operator policy, not on the switch itself.
            require_once __DIR__ . '/Helpers/ChatAiPolicy.php';
            $policy = Helpers\ChatAiPolicy::resolve($this->config ?? [], (int)($chatId ?? $this->chatId));
            $modules = $this->themeProfile($chatId)['modules'];
            return ($policy['images'] && array_intersect(['image', 'image_edit', 'meme'], $modules) !== [])
                || ($policy['image_analysis'] && array_intersect(['question', 'chat', 'game'], $modules) !== []);
        }
        $required=['ai_chat'=>'question','profanity_filter'=>'ai','welcome_enabled'=>'welcome',
            'antispam'=>'spam','spam_fuzzy'=>'spam','media_spotify'=>'spotify','media_instagram'=>'instagram',
            'media_youtube'=>'instagram','media_tiktok'=>'instagram','media_facebook'=>'instagram','media_twitter'=>'instagram','media_pinterest'=>'instagram'];
        return !isset($required[$feature]) || in_array($required[$feature],$this->themeProfile($chatId)['modules'],true);
    }

    public function getModules(): array
    {
        return $this->modules;
    }

    public function getDbPrefix(): string
    {
        return $this->config['dbPrefix'] ?? '';
    }

    public function chatSettingsRepository(): ?Helpers\ChatSettingsRepository
    {
        require_once __DIR__ . '/Helpers/ChatSettings.php';
        if (!isset($this->db->pdo) || !$this->db->pdo instanceof PDO) { return null; }
        require_once __DIR__ . '/Helpers/ChatSettingsRepository.php';
        return new Helpers\ChatSettingsRepository($this->db->pdo, $this->getDbPrefix(), (string)$this->botName, $this->adminIds, $this->config ?? []);
    }

    public function spamRepository(): ?Helpers\SpamRepository
    {
        if (!isset($this->db->pdo) || !$this->db->pdo instanceof PDO) { return null; }
        require_once __DIR__ . '/Helpers/SpamRepository.php';
        return new Helpers\SpamRepository($this->db->pdo,$this->getDbPrefix(),(string)$this->botName);
    }

    public function antiSpamService(): ?Helpers\AntiSpam
    {
        $repository=$this->spamRepository();$settings=$this->chatSettingsRepository();
        if (!$repository || !$settings) { return null; }
        require_once __DIR__ . '/Helpers/AntiSpam.php';
        return new Helpers\AntiSpam($repository,$settings,new Helpers\BotGuardApi($this->urlBase),
            (int)explode(':',(string)$this->botApiToken,2)[0],Helpers\ChatSettings::superAdmins($this->config ?? []),(string)$this->botName,
            fn(string $event)=>$this->log($event),
            fn(int $chat,int $message,int $due)=>$this->scheduleMessageCleanup($chat,$message,$due),
            new Helpers\SemanticSpamMatcher((string)($this->config['chatGptApiKey']??'')),$this->telegramUsername(),new Helpers\ProfileSpamMatcher((string)($this->config['chatGptApiKey']??'')));
    }

    public function scheduleMessageCleanup(int $chat,int $message,int $due): void
    {
        $queue=Helpers\MessageCleanup::configured($this->config);
        $queue->schedule($chat,$message,$due);Helpers\MessageCleanup::wake();
    }

    public function chatLocale(int|string|null $chatId = null): string
    {
        require_once __DIR__ . '/Helpers/Localization.php';
        try {
            return Helpers\Localization::locale($this->chatSettingsRepository()?->get((int)($chatId ?? $this->chatId))['locale'] ?? 'ru');
        } catch (\Throwable $error) {
            $this->log('chat_locale_error=' . $error::class);
            return 'ru';
        }
    }

    /** Shared service client, independent of any model's generated response. */
    public function lyricsClient(): Helpers\LyricsClient
    {
        return new Helpers\LyricsClient($this->config ?? []);
    }

    public function chatAiPolicy(int|string|null $chatId = null): array
    {
        require_once __DIR__ . '/Helpers/ChatAiPolicy.php';
        $chatId = (int)($chatId ?? $this->chatId);
        $policy = Helpers\ChatAiPolicy::resolve($this->config ?? [], $chatId);
        if ($chatId === 0 || (!$policy['images'] && !$policy['image_analysis'])) { return $policy; }
        $settings = $this->chatSettingsRepository()?->get($chatId);
        if (($settings['features']['image_generation'] ?? true) === false) {
            $policy['images'] = $policy['image_analysis'] = false;
        }
        // Only a deliberate opt-in supersedes legacy per-command access rules.
        $policy['image_access_granted'] = ($settings['config']['features']['image_generation'] ?? null) === true;
        return $policy;
    }

    public function t(string $key, array $parameters = [], int|string|null $chatId = null): string
    {
        require_once __DIR__ . '/Helpers/Localization.php';
        $key=$this->themeProfile($chatId)['translations'][$key]??$key;
        return Helpers\Localization::text($key, $parameters, $this->chatLocale($chatId));
    }

    public function th(string $key, array $parameters = [], int|string|null $chatId = null): string
    {
        require_once __DIR__ . '/Helpers/Localization.php';
        return Helpers\Localization::html($key, $parameters, $this->chatLocale($chatId));
    }

    public function chatFeatureEnabled(string $feature, int|string|null $chatId = null): bool
    {
        $chatId = (int)($chatId ?? $this->chatId);
        $repository = $this->chatSettingsRepository();
        if (!$this->featureAvailable($feature,$chatId)) { return false; }
        return $repository ? $repository->enabled($chatId, $feature)
            : (Helpers\ChatSettings::defaults($chatId, $this->adminIds, $this->config['profanityChatIds']??[])[$feature] ?? false);
    }

    public function downloadSourceAllowed(?array $message = null, int|string|null $chatId = null): bool
    {
        require_once __DIR__.'/Helpers/RuntimePolicy.php';
        require_once __DIR__.'/Helpers/DownloadSource.php';
        if ($message === null) {
            $data = $this->incomingMessage->data ?? [];
            $message = $data['callback_query']['message']['reply_to_message']
                ?? $data['message'] ?? $data['edited_message']
                ?? $data['channel_post'] ?? $data['edited_channel_post'] ?? [];
        }
        return Helpers\DownloadSource::allowed($this->config ?? [], $message,
            (int)($chatId ?? $message['chat']['id'] ?? $this->chatId));
    }

    public function chatMediaEnabled(string $url, int|string|null $chatId = null, int $createdAt = 0): bool
    {
        $repository = $this->chatSettingsRepository();
        $feature = Helpers\ChatSettings::mediaFeature($url);
        if ($feature === null) { return false; }
        $chatId = (int)($chatId ?? $this->chatId);
        if ($repository === null) { return $this->chatFeatureEnabled($feature, $chatId); }
        $settings = $repository->get($chatId);
        return $settings['features'][$feature]
            && ($createdAt === 0 || $createdAt >= (int)($settings['active_since'][$feature] ?? 0));
    }

    public function canManageChatSettings(int $chatId, int $userId): bool
    {
        require_once __DIR__ . '/Helpers/ChatSettings.php';
        if ($userId <= 0 || $chatId === 0) { return false; }
        if (in_array($userId, Helpers\ChatSettings::superAdmins($this->config ?? []), true)) { return true; }
        return $chatId < 0 && $this->isAdminInChat($chatId, $userId);
    }

    public function chatSettingsCapabilities(int $chatId): array
    {
        $api = new Helpers\BotGuardApi($this->urlBase);
        $response = $api('getChatMember', ['chat_id' => $chatId,
            'user_id' => (int)explode(':', $this->botApiToken, 2)[0]]);
        $member = !empty($response['ok']) ? ($response['result'] ?? []) : [];
        return ['can_restrict' => ($member['status'] ?? '') === 'administrator' && !empty($member['can_restrict_members']),
            'can_delete' => ($member['status'] ?? '') === 'administrator' && !empty($member['can_delete_messages'])];
    }

    public function registerModules()
    {
        $this->modules = [];
        $commands = [];
        $profile=$this->themeProfile();
        if (empty($profile['legacy_commands'])) { $this->functions=array_values(array_unique(array_merge(['admin','q','c'],array_keys(Helpers\BotProfile::classes($profile))))); }
        foreach (Helpers\BotProfile::classes($profile) as $id => $className) {
            $module = new $className($this);
            foreach ($module->getCommands() as $command) {
                if (isset($commands[$command])) { throw new \RuntimeException('Duplicate module command'); }
                $commands[$command] = $id;
            }
            $this->modules[] = $module;
        }
    }

    /**
     * Get a module by its name.
     */
    public function getModule(string $name): ?\kirde\KobametalBot\Modules\Module
    {
        foreach ($this->modules as $module) {
            if ($module->getName() === $name) {
                return $module;
            }
        }
        return null;
    }

    // " L O C A L   D A T A B A S E "
    public function initDatabase()
    {
        return new Medoo([
            'type' => 'mysql',
            'pdo' => Helpers\PlatformDatabase::connect($this->config),
            'prefix' => $this->config['dbPrefix'],
        ]);
    }


    /**
     * The user record is created or updated.
     */
    public function register()
    {
        $event=$this->incomingMessage->data['message']??[];
        if(isset($this->incomingMessage->data['callback_query'])){
            $callback=$this->incomingMessage->data['callback_query'];
            $event=$callback['message']??[];
            // The message's sender is the bot; the interacting user is callback.from.
            $event['from']=$callback['from']??[];
        }
        $from=$event['from']??[];$userId=(int)($from['id']??0);
        if($userId<=0 || empty($event['chat']['id'])){return;}
        $where=['AND'=>['bot_name'=>$this->botName,'user_id'=>$userId]];
        $ledger=new Helpers\BotGuardRepository($this->db->pdo,$this->getDbPrefix(),(string)$this->botName);
        $notify=$ledger->locked($userId,function()use($from,$userId,$where){
            $profileExists=$this->db->has('bot_users',$where);
            // A membership/profile lookup is not an interaction. Legacy interacting
            // users already have a settings row; do not flood them after deployment.
            $interactionExists=$this->db->has('bot_settings',['AND'=>[
                'bot_name'=>$this->botName,'user_id'=>$userId,'setting'=>'settings']]);
            $newData=['user_first_name'=>$from['first_name']??'',
                'user_last_name'=>$from['last_name']??'','user_username'=>$from['username']??null];
            if(!$profileExists){
                $this->db->insert('bot_users',['bot_name'=>$this->botName,'user_id'=>$userId,
                    'reg_date'=>Medoo::raw('NOW()')]+$newData);
            }else{
                $old=$this->db->get('bot_users',array_keys($newData),$where);
                if($old!==$newData){$this->db->update('bot_users',$newData,$where);}
            }
            // Set the existing interaction marker while still holding the per-user
            // lock, so concurrent message/callback updates cannot notify twice.
            if(!$interactionExists){$this->getSettings($userId);}
            return !$profileExists || !$interactionExists;
        });
        if($notify && !empty($this->config['registrationNoticeRecipient'])){
            $this->sendMessage($this->t('common.new_user',[
                    'name'=>StringsHelper::formatTelegramMention($userId,$from),
                    'full_name'=>htmlspecialchars(trim(($from['first_name']??'').' '.($from['last_name']??'')),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),
                    'chat'=>StringsHelper::formatTelegramChatLink($event['chat'],(string)($event['message_id']??'')),
                    'id'=>(int)$event['chat']['id'],
                ],(int)$this->config['registrationNoticeRecipient']),['chatId'=>(int)$this->config['registrationNoticeRecipient']]);
        }
    }

    /**
     * Command handling
     */
    public function work()
    {
        $this->log($this->incomingMessage->data);
		if ($this->incomingMessage->type === 'callback_query') {
            $this->processCallbackQuery();
            return;
        } 
        
        $textMessage = $this->incomingMessage->data['message']['text'] ?? $this->incomingMessage->data['message']['caption'] ?? '';

        if (!empty($this->incomingMessage->data['message']['from']['is_bot'])) { return; }
        require_once __DIR__ . '/Helpers/CommandRouter.php';
        $routed=Helpers\CommandRouter::forBot($textMessage,$this->telegramUsername());
        if ($routed===null) { return; }
        $textMessage=$routed;
        // combo
        if ($this->themeProfile()['legacy_reactions'] && !$this->processingEditedMessage) {
            $this->chatActions->comboCheck();
        }

        foreach ($this->modules as $module) {
            $module->preProcess($this->incomingMessage);
        }
        
        // Check text message logic
        if (in_array($this->incomingMessage->type, ['text', 'bot_command', 'emoji']) || !empty($textMessage)) {
            // mat check
            $this->chatActions->chatCheck($textMessage);

            // chat message content detection
            $aliasHandled = false;
            if ($this->themeProfile()['legacy_reactions']) {
                $this->chatActions->emojiCheck($textMessage);
                $aliasHandled = $this->chatActions->aliasCheck($textMessage);
                $this->chatActions->keywordCheck($textMessage);
                $this->chatActions->stringCheck($textMessage);
            }

            // Dispatch to modules (commands)
            $commandHandled = $this->dispatchToModules($textMessage);

            if (!$commandHandled && substr(trim($textMessage), 0, 1) === '/') {
                $this->chatActions->suggestCommand($textMessage);
            }

            $this->dispatchPassive($aliasHandled);
		} else if( isset($this->incomingMessage->data['message']['new_chat_members'])) {
			$new_members = $this->incomingMessage->data['message']['new_chat_members'];
            $welcomeSettings = $this->chatSettingsRepository()->get((int)$this->chatId);
			foreach ($new_members as $new_member) {
				if (!empty($new_member['is_bot'])) {
					continue;
				}
                $welcome = Helpers\WelcomeMessage::render($welcomeSettings,$new_member);
                if ($welcome !== null) { $this->sendMessage($welcome); }
			}
		} else {
            $this->dispatchPassive();
        }
    }

    private function dispatchPassive(bool $aliasHandled = false): void
    {
        foreach ($this->modules as $module) {
            if ($aliasHandled && $module->getName() === 'question') {
                continue;
            }
            if ($module->shouldHandle($this->incomingMessage)) {
                if (method_exists($module, 'handlePassive')) {
                    $module->handlePassive($this->incomingMessage);
                } else {
                    $module->handle($this->incomingMessage, []);
                }
            }
        }
    }

    private function dispatchToModules($textMessage): bool
    {
        if (!str_starts_with($textMessage, '/')) {
            return false;
        }
        require_once __DIR__ . '/Helpers/CommandRouter.php';
        $text = Helpers\CommandRouter::forBot($textMessage, $this->telegramUsername());
        if ($text === null) {
            return true;
        }

        $parts = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $token = array_shift($parts);
        if ($this->dispatchCommand($token, $parts)) {
            return true;
        }
        // Clickable legacy forms can encode parameters in the command itself.
        $legacy = explode('_', $token, 2);
        return isset($legacy[1]) && $this->dispatchCommand($legacy[0], [
            ...explode('_', $legacy[1], 3), ...$parts,
        ]);
    }

    private function dispatchCommand(string $token, array $params): bool
    {
        $command = strtolower($token);
        foreach ($this->modules as $module) {
            if (in_array($command, $module->getCommands(), true)) {
                if ($module->isEnabledForUser($this->userId)) {
                    $this->function = $module->getName();
                    $module->handle($this->incomingMessage, $params);
                }
                // A disabled command is still known, including its full underscore form.
                return true;
            }
        }
        return false;
    }

    public function answerCallbackQuery($callbackQueryId, $text = null, $showAlert = false)
    {
        $data = [
            'callback_query_id' => $callbackQueryId,
            'show_alert' => $showAlert
        ];
        if ($text) {
            $data['text'] = $text;
        }
        $url = $this->urlBase . "/answerCallbackQuery";
        $this->send($url, $data);
    }

    public function processCallbackQuery()
    {
        if (!isset($this->incomingMessage->data['callback_query'])) {
            return;
        }
        $callbackQuery = $this->incomingMessage->data['callback_query'];
        $callbackData = $callbackQuery['data'] ?? '';
        $callbackQueryId = $callbackQuery['id'];

        if (str_starts_with($callbackData, 'sp|')) {
            $module = $this->getModule('spam');
            if ($module === null && str_starts_with($callbackData, 'sp|undo|')) {
                $module = new Modules\SpamModule($this);
            }
            $handlers = [$module];
        } elseif (str_starts_with($callbackData, 'cs|')) {
            $handlers = [$this->getModule('chat_settings')];
        } elseif (str_starts_with($callbackData, 'long_response|')) {
            $this->handleLongResponseCallback($callbackData, $callbackQuery);
            return;
        } else {
            $handlers = $this->modules;
        }

        // Only the first answer is visible. Give the handler its chance to show an alert.
        foreach ($handlers as $module) {
            if ($module?->handleCallback($callbackData, $callbackQuery)) {
                return;
            }
        }
        $this->answerCallbackQuery($callbackQueryId);
    }

    private function handleLongResponseCallback(string $callbackData, array $callbackQuery): void
    {
        if (!preg_match('/^long_response\|([a-f0-9]{16})\|(\d+)$/', $callbackData, $matches)) {
            $this->answerCallbackQuery($callbackQuery['id'], $this->t('common.invalid_page'), true);
            return;
        }

        $token = $matches[1];
        $pageIndex = (int)$matches[2];
        $cache = new CacheHelper();
        $cached = $cache->get($this->longResponseCacheKey($token));
        $pages = is_array($cached['pages'] ?? null) ? $cached['pages'] : [];

        if (!isset($pages[$pageIndex])) {
            $this->answerCallbackQuery($callbackQuery['id'], $this->t('common.expired'), true);
            return;
        }

        $message = $callbackQuery['message'] ?? [];
        $chatId = $message['chat']['id'] ?? null;
        $messageId = $message['message_id'] ?? null;
        if (!$chatId || !$messageId) {
            $this->answerCallbackQuery($callbackQuery['id'], $this->t('common.page_failed'), true);
            return;
        }

        $nextPage = $pageIndex + 1;
        $params = ['chatId' => $chatId];
        if (isset($pages[$nextPage])) {
            $params['reply_markup'] = $this->buildLongResponseKeyboard(
                $token,
                $nextPage,
                count($pages),
                null,
                $chatId
            );
        }

        $format = ($cached['format'] ?? 'html') === 'markdown' ? 'markdown' : 'html';
        $page = $pages[$pageIndex];
        if ($format === 'html') {
            $page = StringsHelper::preserveHtmlLineBreaksForRichMessage($page);
        }
        $result = $this->sendRichMessage([$format => $page], $params);
        if (empty($result['ok'])) {
            if (!empty($result['delivery_uncertain']) || !empty($result['partial_delivery'])) {
                $this->editMessageReplyMarkup($chatId, $messageId);
            }
            $this->answerCallbackQuery($callbackQuery['id'], $this->t('common.page_failed'), true);
            return;
        }
        $this->editMessageReplyMarkup($chatId, $messageId);
        $this->answerCallbackQuery(
            $callbackQuery['id'],
            $this->t('common.page', ['page' => $pageIndex + 1, 'total' => count($pages)], $chatId)
        );

        if (!isset($pages[$nextPage])) {
            $cache->delete($this->longResponseCacheKey($token));
        }
    }

    public function editMessageReplyMarkup($chatId, $messageId, ?string $replyMarkup = null)
    {
        return $this->send($this->urlBase . '/editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => $replyMarkup ?? json_encode(['inline_keyboard' => []])
        ]);
    }

    /** Use the address validated by CommandReply::panelTarget before the action. */
    public function editPanelText(int $chatId, array $target, string $text, string $keyboard): mixed
    {
        if (isset($target['message_id'])) {
            return $this->editMessageText($chatId, $target['message_id'], $text, ['reply_markup' => $keyboard]);
        }
        return $this->send($this->urlBase . '/editEphemeralMessageText', $target + [
            'chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'html', 'reply_markup' => $keyboard,
        ]);
    }

    public function editMessageText($chatId, $messageId, string $text, array $params = [])
    {
        $post = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => $params['parse_mode'] ?? 'html',
        ];
        if (isset($params['reply_markup'])) {
            $post['reply_markup'] = $params['reply_markup'];
        } else {
            // Remove inline keyboard by default
            $post['reply_markup'] = json_encode(['inline_keyboard' => []]);
        }
        $url = $this->urlBase . '/editMessageText';
        return $this->send($url, $post);
    }

    /** Returns the file contents, or false if it is unavailable or larger than $maxBytes. */
    public function downloadImage($photoId, int $maxBytes = self::DOWNLOAD_MAX_BYTES)
    {
        $path = tempnam(Helpers\RuntimeConfig::path('temp', sys_get_temp_dir()), 'engine_image_');
        if ($path === false) {
            return false;
        }
        try {
            if (!$this->downloadFileToPath($photoId, $path, $maxBytes, self::IMAGE_READY_TIMEOUT_MS)) {
                return false;
            }
            $bytes = file_get_contents($path);
            return $bytes === '' ? false : $bytes;
        } finally {
            @unlink($path);
        }
    }

    /**
     * Stream a Telegram file to disk instead of retaining the whole payload in
     * PHP memory. This is used for large video context in /q and /i.
     */
    public function downloadFileToPath(
        $fileId,
        string $destination,
        int $maxBytes = 0,
        int $readyTimeoutMs = self::LOCAL_FILE_READY_TIMEOUT_MS
    ): bool
    {
        $localFilePath = $this->requestTelegramFilePath(
            $this->urlBase . '/getFile?file_id=' . rawurlencode((string)$fileId)
        );
        if ($localFilePath !== null) {
            if (
                str_starts_with($localFilePath, '/') &&
                $this->copyLocalFileWhenReady($localFilePath, $destination, $maxBytes, $readyTimeoutMs)
            ) {
                $this->log('Successfully streamed local Telegram file to temporary storage.');
                return true;
            }

            $localFileUrl = str_replace(
                '/bot' . $this->botApiToken,
                '/file/bot' . $this->botApiToken,
                $this->urlBase
            ) . '/' . ltrim($localFilePath, '/');
            if ($this->downloadUrlToPath($localFileUrl, $destination, true, $maxBytes)) {
                $this->log('Successfully streamed Telegram file via local HTTP.');
                return true;
            }
        }

        $officialBase = 'https://api.telegram.org/bot' . $this->botApiToken;
        $officialFilePath = $this->requestTelegramFilePath(
            $officialBase . '/getFile?file_id=' . rawurlencode((string)$fileId),
            false
        );
        if ($officialFilePath !== null) {
            $officialFileUrl = 'https://api.telegram.org/file/bot' . $this->botApiToken . '/' .
                ltrim($officialFilePath, '/');
            if ($this->downloadUrlToPath($officialFileUrl, $destination, false, $maxBytes)) {
                $this->log('Successfully streamed Telegram file via official HTTP.');
                return true;
            }
        }

        @unlink($destination);
        $this->log('All streamed download methods failed for Telegram file.');
        return false;
    }

    private function requestTelegramFilePath(string $url, bool $verifySsl = true): ?string
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        if (!$verifySsl) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }
        $response = curl_exec($ch);
        curl_close($ch);
        if (!is_string($response) || $response === '') {
            return null;
        }
        $json = json_decode($response, true);
        $path = $json['result']['file_path'] ?? null;
        return !empty($json['ok']) && is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * In local mode getFile may return an absolute path while the Bot API is
     * still downloading a large file into that location. Wait for the file
     * to become readable instead of treating that short window as a permanent
     * media failure.
     */
    private function copyLocalFileWhenReady(
        string $source,
        string $destination,
        int $maxBytes,
        int $timeoutMs = self::LOCAL_FILE_READY_TIMEOUT_MS,
        int $pollMicroseconds = self::LOCAL_FILE_READY_POLL_MICROSECONDS,
        ?callable $sleep = null
    ): bool {
        $deadline = hrtime(true) + max(0, $timeoutMs) * 1000000;
        $sleep ??= static function (int $microseconds): void {
            usleep($microseconds);
        };

        do {
            clearstatcache(true, $source);
            if ($maxBytes > 0 && is_file($source) && filesize($source) > $maxBytes) {
                break; // Waiting cannot make an oversized file acceptable.
            }
            if (is_file($source) && is_readable($source) && $this->copyFileStream($source, $destination, $maxBytes)) {
                return true;
            }

            if (hrtime(true) >= $deadline) {
                break;
            }
            $sleep(max(1, $pollMicroseconds));
        } while (true);

        @unlink($destination);
        return false;
    }

    private function copyFileStream(string $source, string $destination, int $maxBytes): bool
    {
        $input = @fopen($source, 'rb');
        $output = @fopen($destination, 'wb');
        if ($input === false || $output === false) {
            if (is_resource($input)) fclose($input);
            if (is_resource($output)) fclose($output);
            return false;
        }
        $copied = stream_copy_to_stream($input, $output, $maxBytes > 0 ? $maxBytes + 1 : -1);
        fclose($input);
        fclose($output);
        if ($copied === false || $copied <= 0 || ($maxBytes > 0 && $copied > $maxBytes)) {
            @unlink($destination);
            return false;
        }
        return true;
    }

    private function downloadUrlToPath(string $url, string $destination, bool $verifySsl, int $maxBytes): bool
    {
        $output = @fopen($destination, 'wb');
        if ($output === false) {
            return false;
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_FILE, $output);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
        curl_setopt($ch, CURLOPT_TIMEOUT, 180);
        if ($maxBytes > 0) {
            curl_setopt($ch, CURLOPT_NOPROGRESS, false);
            curl_setopt(
                $ch,
                CURLOPT_XFERINFOFUNCTION,
                static fn(
                    $curl,
                    float $downloadSize,
                    float $downloaded,
                    float $uploadSize,
                    float $uploaded
                ): int =>
                    ($downloadSize > $maxBytes || $downloaded > $maxBytes) ? 1 : 0
            );
        }
        if (!$verifySsl) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }
        $success = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($output);
        $downloadedBytes = is_file($destination) ? filesize($destination) : false;
        if (
            $success &&
            $httpCode === 200 &&
            $downloadedBytes !== false &&
            $downloadedBytes > 0 &&
            ($maxBytes <= 0 || $downloadedBytes <= $maxBytes)
        ) {
            return true;
        }
        @unlink($destination);
        return false;
    }


    /**
     * Read permissions from the database
     */
    public function getSettings($userId)
    {
        $result = $this->db->get("bot_settings", [
            "value"
        ], [
                "AND" => [
                    "bot_name" => $this->botName,
                    "user_id" => $userId,
                    "setting" => "settings"
                ]
            ]
        );

        if (isset($result['value'])) {
            $settings = json_decode(gzinflate(base64_decode($result['value'])), true);
            ksort($settings);
            return $settings;
        } else {
            $settings = array();
            $settingsEncoded = base64_encode(gzdeflate(json_encode($settings), 9));

            $this->db->insert("bot_settings", [
                    "bot_name" => $this->botName,
                    "user_id" => $userId,
                    "setting" => "settings",
                    "value" => $settingsEncoded
                ]
            );
            ksort($settings);
            return $settings;
        }

    }


    /**
     * Write permissions to database.
     */
    public function updateSettings($userId, $settings)
    {
        // Remove unknown functions.
        foreach (array_keys($settings) as $key) {
            if (array_search($key, $this->functions, true) === false) {
                unset($settings[$key]);
            }
        }

        // Mark functions not yet defined as disabled.
        foreach ($this->functions as $function) {
            if (!isset($settings[$function])) {
                $settings[$function] = 0;
            }
        }

        $settingsEncoded = base64_encode(gzdeflate(json_encode($settings), 9));

        $this->db->update("bot_settings", [
            "value" => $settingsEncoded
        ], [
                "AND" => [
                    "setting" => "settings",
                    "bot_name" => $this->botName,
                    "user_id" => $userId
                ]
            ]
        );

        return $settings;
    }


    /**
     * Read UserId for Username from DB based on bot_users
     */
    public function getUserId($userName)
    {
        $getUserId = false;

        $result = $this->db->get("bot_users", [
            "user_id"
        ], [
                "AND" => [
                    "bot_name" => $this->botName,
                    "user_username" => $userName
                ]
            ]
        );

        if (isset($result['user_id'])) {
            $getUserId = $result['user_id'];
        }
        return $getUserId;

    }

    /**
     * Resolves a username for permission changes. Usernames can be released and
     * taken by someone else, so Telegram must confirm that a stored match is current.
     *
     * @return int|false
     */
    public function confirmedUserId(string $username): int|false
    {
        $username = ltrim($username, '@');
        if ($username === '') { return false; }
        $candidates = $this->db->select('bot_users', 'user_id', ['AND' => [
            'bot_name' => $this->botName, 'user_username' => $username,
        ]]) ?: [];
        foreach ($candidates as $candidate) {
            $user = null;
            $this->checkMemberStatus($this->chatId, $candidate, $user);
            $user ??= $this->send($this->urlBase . '/getChat', ['chat_id' => $candidate])['result'] ?? null;
            if (strcasecmp((string)($user['username'] ?? ''), $username) === 0) { return (int)$candidate; }
        }
        return false;
    }

    protected function send($url, $postString, $retries = 0)
    {
        $upload = is_array($postString) && array_any($postString,
            static fn($value) => $value instanceof CURLFile || $value instanceof \CURLStringFile);
        $waitBudget = 10;
        for ($attempt = max(0, (int)$retries); ; $attempt++) {
            $method = basename((string)parse_url($url, PHP_URL_PATH));
            $this->log("Request: /" . $method . "\nPayload: " . (is_array($postString) || is_object($postString) ? print_r($postString, true) : $postString));
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => $upload ? 180 : 30,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $postString,
            ]);
            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $this->log("Response: " . $raw);

            // A timeout or a lost response may follow a successful publication.
            // Only DNS and connection failures prove the POST never reached Telegram.
            $unconnected = in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_CONNECT], true);
            if ($raw === false && $unconnected && $attempt < 2) {
                sleep($attempt + 1);
                continue;
            }

            $reply = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_bool($reply['ok'] ?? null) || ($reply['ok'] && $http >= 400)) {
                return ['ok' => false, 'error_code' => $http, 'curl_errno' => $errno,
                    'description' => 'Telegram returned no valid confirmation', 'delivery_uncertain' => !$unconnected];
            }
            if ($reply['ok']) { return $reply; }

            $code = (int)($reply['error_code'] ?? $http);
            if ($code !== 0) { $reply['error_code'] = $code; }
            if ($attempt >= 2) { return $reply; }
            $delay = $reply['parameters']['retry_after'] ?? null;
            if ($code === 429 && is_int($delay) && $delay > 0 && $delay <= $waitBudget) {
                $waitBudget -= $delay;
                sleep($delay);
                continue;
            }
            // Only an explicit local method rejection permits switching transports.
            $segment = '/bot' . $this->botApiToken . '/';
            if ($code === 404 && parse_url($url, PHP_URL_HOST) !== 'api.telegram.org'
                && ($pos = strpos($url, $segment)) !== false) {
                $url = 'https://api.telegram.org' . substr($url, $pos);
                continue;
            }
            return $reply;
        }
    }

    /** Preserve successful return conventions, but never hide a failed part. */
    private static function deliveryResult(array $responses, array $params, bool $last = false): mixed
    {
        if (!empty($params['return_all'])) { return $responses; }
        foreach ($responses as $index => $response) {
            if (empty($response['ok'])) {
                if ($index > 0 && is_array($response)) { $response['partial_delivery'] = true; }
                return $response;
            }
        }
        return $last && $responses ? end($responses) : ($responses[0] ?? null);
    }

    public function sendChatAction($action = 'typing', $param = [])
    {
        $post = [
            'chat_id' => $param['chatId'] ?? $this->chatId,
            'action' => $action
        ];
        $url = $this->urlBase . "/sendChatAction";
        $this->send($url, $this->withTopic($post, $param));
    }

    /**
     * Send a rich message using Telegram Rich Message API.
     */
    public function sendRichMessage($richMessage, $param = [])
    {
        if (empty($param['chatId'])) {
            $chatId = $this->chatId;
        } else {
            $chatId = $param['chatId'];
        }

        // A failed rich send must fall back to the original, not to the preview label.
        $outgoing = $richMessage;
        if (!empty($param['preview_reply']) && isset($richMessage['html'])
            && ($offset = StringsHelper::replyPreviewOffset($richMessage['html'])) !== null) {
            $html = $richMessage['html'];
            $label = htmlspecialchars($this->t('common.read_more', [], $chatId), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $preview = substr($html, 0, $offset) . '<details><summary>' . $label . '</summary>'
                . substr($html, $offset) . '</details>';
            if (mb_strlen($preview, 'UTF-8') <= self::RICH_MESSAGE_CHARACTER_LIMIT) {
                $outgoing['html'] = $preview;
            }
        }
        $post = [
            'chat_id' => $chatId,
            'rich_message' => json_encode($outgoing)
        ];

        if (!empty($param['message_thread_id'])) {
            $post['message_thread_id'] = $param['message_thread_id'];
        }

        // Map reply parameters
        if (!empty($param['reply_to_message_id'])) {
            $post['reply_parameters'] = json_encode([
                'message_id' => $param['reply_to_message_id']
            ]);
        } elseif (!empty($param['reply'])) {
            if (isset($this->messageId)) {
                $post['reply_parameters'] = json_encode([
                    'message_id' => $this->messageId
                ]);
            }
        }

        if (!empty($param['reply_markup'])) {
            $post['reply_markup'] = $param['reply_markup'];
        }

        $response = $this->sendTextRequest('sendRichMessage', $post, $param);

        if (empty($response['ok'])) {
            // A plain fallback is a second publication too. Only retry format/method rejections.
            if (!is_array($response) || isset($response['delivery_uncertain'])
                || !in_array($response['error_code'] ?? 400, [400, 404], true)) {
                return !empty($param['return_all']) ? [$response] : $response;
            }
            $this->log('sendRichMessage failed; falling back to sendMessage: ' . json_encode($response, JSON_UNESCAPED_UNICODE));
            $html = $richMessage['html'] ?? '';
            if (str_contains($richMessage['markdown'] ?? '', '||')) {
                $html = StringsHelper::markdownToHtml($richMessage['markdown']);
            }
            // Keep table rows, spoilers, list numbers and safe links on the ordinary transport.
            if ($outgoing !== $richMessage || stripos($html, '<tg-spoiler>') !== false || (!empty($param['expand']) && $html !== '')) {
                return $this->sendTextFallback($html, $param, true);
            }
            return $this->sendTextFallback($this->richMessageToPlainText((array)$richMessage), $param);
        }

        $this->log($this->db->log());
        if(!empty($this->db->pdo->errorInfo()[1])) {
            $this->log($this->db->pdo->errorInfo());
        }

        if (!empty($param['return_all'])) {
            return [$response];
        }
        return $response;
    }

    private function richMessageToPlainText(array $richMessage): string
    {
        if (isset($richMessage['markdown']) && is_string($richMessage['markdown'])) {
            return trim($richMessage['markdown']);
        } elseif (isset($richMessage['html']) && is_string($richMessage['html'])) {
            $html = $richMessage['html'];
        } else {
            return trim(json_encode($richMessage, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $html = preg_replace('/<\/(p|div|li|tr|h[1-6]|blockquote)>/i', "$0\n", $html);
        $html = preg_replace('/<br\s*\/?>/i', "\n", $html);
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace("/\n{3,}/", "\n\n", $plain);

        return trim($plain);
    }

    private function sendTextFallback(string $text, array $param, bool $richHtml = false)
    {
        $chatId = $param['chatId'] ?? $this->chatId;
        if ($richHtml) {
            $ordinary = StringsHelper::ordinaryHtml($text);
            if (str_contains($text, '<table>') && mb_strlen($ordinary, 'UTF-8') > 3500) {
                // Split before flattening so the packer can still see row boundaries.
                $parts = [];
                foreach (StringsHelper::splitRenderedHtml($text, 3500) as $chunk) {
                    $part = StringsHelper::ordinaryHtml($chunk);
                    if ($part !== '') { array_push($parts, ...StringsHelper::splitRenderedHtml($part, 3500)); }
                }
            } else {
                $parts = $ordinary === '' ? [] : StringsHelper::splitRenderedHtml($ordinary, 3500);
            }
        } else {
            $parts = $text === '' ? [] : StringsHelper::splitMarkdownMessage($text, 4000);
        }
        if (!$parts) {
            $parts = [$this->t('common.render_failed', [], $param['chatId'] ?? null)];
        }
        $responses = [];

        foreach (array_values($parts) as $index => $part) {
            $post = [
                'chat_id' => $chatId,
                'text' => $part
            ];
            if ($richHtml) {
                $post['parse_mode'] = 'HTML';
            }
            if ($index === 0) {
                if (!empty($param['reply_to_message_id'])) {
                    $post['reply_to_message_id'] = $param['reply_to_message_id'];
                } elseif (!empty($param['reply']) && isset($this->messageId)) {
                    $post['reply_to_message_id'] = $this->messageId;
                }
                if (!empty($param['reply_markup'])) {
                    $post['reply_markup'] = $param['reply_markup'];
                }
            }
            if (!empty($param['nopreview'])) {
                $post['disable_web_page_preview'] = 1;
            }
            $responses[] = $this->sendTextRequest('sendMessage', $post, $param);
            if (empty(end($responses)['ok'])) { break; }
        }

        return self::deliveryResult($responses, $param);
    }

    private function sendRichTextParts(array $parts, string $format, array $param = [])
    {
        $responses = [];
        if ($format === 'html') {
            $rendered = [];
            foreach ($parts as $part) {
                $html = StringsHelper::preserveHtmlLineBreaksForRichMessage($part);
                array_push($rendered, ...StringsHelper::splitRenderedHtml($html, self::RICH_MESSAGE_CHARACTER_LIMIT));
            }
            $parts = $rendered;
            $param['preview_reply'] = count($parts) === 1 && !empty($param['preview_reply']);
        }
        foreach (array_values($parts) as $index => $part) {
            $partParam = $param;
            if ($index > 0) {
                unset($partParam['reply'], $partParam['reply_to_message_id'], $partParam['reply_markup']);
            }
            $sent = $this->sendRichMessage([$format => $part], $partParam);
            if (!empty($param['return_all'])) {
                // A failed rich part can yield several ordinary message IDs.
                array_push($responses, ...$sent);
            } else {
                $responses[] = $sent;
            }
            if (empty(end($responses)['ok'])) { break; }
        }

        return self::deliveryResult($responses, $param);
    }

    private function sendPaginatedRichText(array $pages, string $format, array $param = [])
    {
        if (count($pages) <= 1 || isset($param['ephemeral_message_parameters'])) {
            return $this->sendRichTextParts($pages, $format, $param);
        }

        $token = bin2hex(random_bytes(8));
        (new CacheHelper())->set($this->longResponseCacheKey($token), [
            'pages' => array_values($pages),
            'format' => $format
        ], self::LONG_RESPONSE_CACHE_TTL);

        $param['reply_markup'] = $this->buildLongResponseKeyboard(
            $token,
            1,
            count($pages),
            $param['reply_markup'] ?? null,
            $param['chatId'] ?? null
        );

        return $this->sendRichTextParts([$pages[0]], $format, $param);
    }

    private function buildLongResponseKeyboard(
        string $token,
        int $nextPage,
        int $pageCount,
        ?string $existingMarkup = null,
        int|string|null $chatId = null
    ): string {
        $keyboard = json_decode((string)$existingMarkup, true);
        $rows = is_array($keyboard['inline_keyboard'] ?? null)
            ? $keyboard['inline_keyboard']
            : [];
        $rows[] = [[
            'text' => $this->t('common.continue', ['page' => $nextPage + 1, 'total' => $pageCount], $chatId),
            'callback_data' => 'long_response|' . $token . '|' . $nextPage
        ]];

        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    private function longResponseCacheKey(string $token): string
    {
        return 'long_response_' . $this->botName . '_' . $token;
    }

    public function sendInitiatorReply(IncomingMessage $source, string $text, array $params = []): mixed
    {
        $command = $source->data['message'] ?? [];
        if ((int)($command['chat']['id'] ?? 0) !== (int)$this->chatId) {
            return null;
        }
        if ((int)$this->chatId > 0 && ($command['chat']['type'] ?? '') === 'private') {
            return $this->sendMessage($text, $params);
        }
        $address = Helpers\CommandReply::ephemeralParameters($command, !empty($params['reply']));
        if ($address === null) {
            return null;
        }
        unset($params['reply'], $params['reply_to_message_id'], $params['chatId'], $params['allowfile']);
        return $this->sendMessage($text, $address + $params);
    }

    /** Every part, including a plain-text fallback, must keep the original recipient. */
    private function withTopic(array $post, array $params): array
    {
        if (array_key_exists('message_thread_id', $params)) {
            // Queued deliveries can explicitly opt out of the current update's topic.
            if (!empty($params['message_thread_id'])) {
                $post['message_thread_id'] = $params['message_thread_id'];
            } else {
                unset($post['message_thread_id']);
            }
            return $post;
        }
        $message = $this->incomingMessage->data['message']
            ?? $this->incomingMessage->data['callback_query']['message']
            ?? $this->incomingMessage->data['edited_message'] ?? [];
        if (!empty($message['is_topic_message']) && ($message['message_thread_id'] ?? 0) > 0
            && isset($message['chat']['id']) && (string)$message['chat']['id'] === (string)$post['chat_id']) {
            $post['message_thread_id'] ??= $message['message_thread_id'];
        }
        return $post;
    }

    private function sendTextRequest(string $method, array $post, array $params): mixed
    {
        if (isset($params['ephemeral_message_parameters'])) {
            $post += array_intersect_key($params, array_flip(['ephemeral_message_parameters', 'message_thread_id', 'reply_parameters']));
        }
        return $this->send($this->urlBase . '/' . $method, $this->withTopic($post, $params));
    }

    /** Send the full answer without pagination; only rendered Markdown tables need rich delivery. */
    private function sendExpandedMessage(string $text, array $param): mixed
    {
        $markdown=strtolower($param['parse_mode']??'')==='markdown';
        if ($markdown) {
            $html = StringsHelper::markdownToHtml($text);
            if (str_contains($html, '<table>')) {
                return $this->sendRichTextParts([$html], 'html', $param);
            }
            $text = StringsHelper::ordinaryHtml($html);
        }
        // Statistics entries are complete HTML lines: keep a mention and its href together.
        $parts=[]; $current='';
        if ($markdown) { $parts = StringsHelper::splitRenderedHtml($text, 3500); }
        else foreach (explode("\n",StringsHelper::sanitizeTelegramHtml($text)) as $line) {
            if ($current!=='' && mb_strlen($current."\n".$line,'UTF-8')>3500) { $parts[]=$current; $current=''; }
            if (mb_strlen($line,'UTF-8')>3500) {
                foreach (StringsHelper::splitTelegramHtmlMessage($line,3500) as $piece) { $parts[]=$piece; }
            } else { $current.=($current!==''?"\n":'').$line; }
        }
        if ($current!=='') { $parts[]=$current; }
        $responses = [];
        foreach ($parts as $i => $part) {
            $post = ['chat_id'=>$param['chatId'] ?? $this->chatId, 'text'=>$part, 'parse_mode'=>'HTML'];
            if (!empty($param['nopreview'])) { $post['disable_web_page_preview']=1; }
            if ($i===0) {
                if (!empty($param['reply_to_message_id'])) { $post['reply_to_message_id']=$param['reply_to_message_id']; }
                elseif (!empty($param['reply']) && isset($this->messageId)) { $post['reply_to_message_id']=$this->messageId; }
            }
            $responses[]=$this->sendTextRequest('sendMessage', $post, $param);
            if (empty(end($responses)['ok'])) { break; }
        }
        return self::deliveryResult($responses, $param);
    }

    public function sendMessage($text, $param = [])
    {
        if(empty($text)) {
            return;
        }
        if (!$this->claimEditedMessageAction('message', (string)$text, $param)) {
            $this->log('Duplicate edited-message response suppressed for message ' . $this->messageId);
            return;
        }
        if (!empty($param['nohtml'])) {
            // Literal text: send it escaped, so that no part of it becomes markup.
            $text = htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            unset($param['nohtml'], $param['parse_mode']);
        }
        if (!empty($param['expand'])) { return $this->sendExpandedMessage((string)$text, $param); }
        // Internally authored, escaped HTML (e.g. source-display cards). The caller
        // bounds each payload below the rich transport limit. Keep edit deduplication,
        // line-break conversion, reply routing and the existing failure fallback.
        if (!empty($param['literal_rich_html'])) {
            return $this->sendRichTextParts([$text], 'html', $param);
        }
        $parseMode = $param['parse_mode'] ?? null;
        if ($parseMode && in_array(strtolower($parseMode), ['markdown', 'markdownv2'])) {
            // Render the whole document before deciding whether a single
            // compact but paragraph-heavy reply needs a disclosure.
            if (StringsHelper::shouldUseLongRichTransport($text)) {
                $param['preview_reply'] = true;
                return $this->sendRichTextParts([StringsHelper::markdownToHtml($text)], 'html', $param);
            }
            if (StringsHelper::shouldPaginateLongResponse(
                $text,
                self::LONG_RESPONSE_LINES_PER_PAGE,
                self::RICH_MESSAGE_CHARACTER_LIMIT
            )) {
                $pages = StringsHelper::splitMarkdownResponsePages(
                    $text,
                    self::LONG_RESPONSE_LINES_PER_PAGE,
                    self::RICH_MESSAGE_CHARACTER_LIMIT
                );
                return $this->sendPaginatedRichText($pages, 'markdown', $param);
            }
            $parts = StringsHelper::splitMarkdownMessage($text, self::RICH_MESSAGE_CHARACTER_LIMIT);
            return $this->sendRichTextParts($parts, 'markdown', $param);
        }

        if (!$parseMode || strtolower($parseMode) === 'html') {
            $text = StringsHelper::sanitizeTelegramHtml($text);
            $this->log("SanitizedBeforeSplit: " . $text);
            
            // Check if we should use sendRichMessage (due to large size or new rich formatting tags)
            $longRich = StringsHelper::shouldUseLongRichTransport($text);
            $shouldPaginate = StringsHelper::shouldPaginateLongResponse(
                $text,
                self::LONG_RESPONSE_LINES_PER_PAGE,
                self::RICH_MESSAGE_CHARACTER_LIMIT
            );
            $requiresRichTransport = mb_strlen($text, 'UTF-8') > 4096;
            $hasRichTags = preg_match('/<(ul|ol|li|table|tr|td|th|h[1-6]|p|details|summary|hr|footer|aside|cite|mark|sub|sup|tg-reference|tg-time|tg-math|tg-spoiler)\b/i', $text);

            if ($longRich) {
                return $this->sendRichTextParts([$text], 'html', $param);
            }

            if ($shouldPaginate) {
                $pages = StringsHelper::splitHtmlResponsePages(
                    $text,
                    self::LONG_RESPONSE_LINES_PER_PAGE,
                    self::RICH_MESSAGE_CHARACTER_LIMIT
                );
                return $this->sendPaginatedRichText($pages, 'html', $param);
            }

            if ($requiresRichTransport || $hasRichTags) {
                return $this->sendRichTextParts([$text], 'html', $param);
            }
            
            $messages = StringsHelper::splitTelegramHtmlMessage($text);
        } else {
            // For MarkdownV2 or others, split by simple length if needed, or send as is if short.
            // For now, if it's not HTML, we just don't sanitize it as HTML.
            $messages = [$text]; 
            // TODO: properly split markdown if needed.
        }

        if (empty($param['chatId'])) {
            $chatId = $this->chatId;
        } else {
            $chatId = $param['chatId'];
        }
		$responses = [];
		if(count($messages) > 1 && empty($param['allowfile']) || count($messages) == 1) {
			foreach ($messages as $text) {
				$param['tryCount'] = empty($param['tryCount']) ? 0 : $param['tryCount'];
                $post_string = [];
                if(!empty($param['parse_mode'])) {
                    $post_string["parse_mode"] = $param['parse_mode'];
                } else {
                    $post_string["parse_mode"] = "html";
                }
                $post_string["chat_id"] = $chatId;
                $post_string["text"] = $text;
                if(!empty($param['reply_to_message_id'])) {
                    $post_string["reply_to_message_id"] = $param['reply_to_message_id'];
                } else if(!empty($param['reply'])) {
                    if (isset($this->messageId)) {
                        $post_string["reply_to_message_id"] = $this->messageId;
                    }
                }
				if(!empty($param['nopreview'])) $post_string["disable_web_page_preview"] = 1;
				if(!empty($param['reply_markup'])) $post_string["reply_markup"] = $param['reply_markup'];
                $responses[] = $this->sendTextRequest('sendMessage', $post_string, $param);
                if (empty(end($responses)['ok'])) { break; }
			}
		} else {
			$filename = Helpers\RuntimeConfig::path('temp',__DIR__.'/temp') . "/dump_".bin2hex(random_bytes(8)).".txt";
			$fp = fopen($filename, "w");
			fwrite($fp, str_replace(",{", ",\n{", $text));
			fclose($fp);
			//$file_name_with_full_path = realpath($filename);
			$responses[] = $this->sendDocument($filename, $param);
		}
		$this->log($this->db->log());
		if(!empty($this->db->pdo->errorInfo()[1])) {
			$this->log($this->db->pdo->errorInfo());
		}
        return self::deliveryResult($responses, $param, true);
	}

    /**
     * Reserve an outgoing action produced by an edited message. The same
     * response may be triggered by several edit deliveries or later edits,
     * but it must only be emitted once for a source Telegram message.
     */
    private function claimEditedMessageAction(string $actionType, string $payload, array $param = []): bool
    {
        if (!$this->processingEditedMessage) {
            return true;
        }

        $targetChatId = (string)($param['chatId'] ?? $this->chatId);
        $replyTo = (string)($param['reply_to_message_id'] ?? (!empty($param['reply']) ? $this->messageId : ''));
        $action = [
            'action' => $actionType,
            'target_chat_id' => $targetChatId,
            'source_message_id' => (string)$this->messageId,
            'reply_to_message_id' => $replyTo,
            'payload' => $payload,
        ];
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $signature = hash('sha256', json_encode(['bot_name' => $this->botName] + $action, $flags | JSON_INVALID_UTF8_SUBSTITUTE));

        // Pre-upgrade reservations still suppress repeats for the bot that created them.
        $legacySignature = hash('sha256', json_encode($action, $flags));
        if ($this->db->has('bot_edited_message_actions', [
            'bot_name' => $this->botName,
            'action_hash' => [$signature, $legacySignature],
        ])) {
            return false;
        }

        try {
            $statement = $this->db->insert('bot_edited_message_actions', [
                'action_hash' => $signature,
                'bot_name' => $this->botName,
                'chat_id' => $this->chatId,
                'message_id' => $this->messageId,
                'action_type' => $actionType,
                'payload' => $payload,
            ]);
        } catch (\PDOException $exception) {
            // A concurrent delivery can win the unique-key race after has().
            if ($this->db->has('bot_edited_message_actions', ['action_hash' => $signature])) {
                return false;
            }
            throw $exception;
        }

        return $statement !== false && $statement->rowCount() === 1;
    }

    /**
     * Reserve a source-message action across both the original delivery and
     * later edits. This is used for expensive passive actions (for example,
     * downloading a media URL) whose outgoing filename may change between
     * runs and therefore cannot be deduplicated by sendMessage().
     */
    public function claimSourceMessageAction(string $actionType, string $payload): bool
    {
        $signature = $this->sourceMessageActionHash($actionType, $payload);

        if ($this->db->has('bot_edited_message_actions', ['action_hash' => $signature])) {
            return false;
        }

        try {
            $statement = $this->db->insert('bot_edited_message_actions', [
                'action_hash' => $signature,
                'bot_name' => $this->botName,
                'chat_id' => $this->chatId,
                'message_id' => $this->messageId,
                'action_type' => $actionType,
                'payload' => $payload,
            ]);
        } catch (\PDOException $exception) {
            if ($this->db->has('bot_edited_message_actions', ['action_hash' => $signature])) {
                return false;
            }
            throw $exception;
        }

        return $statement !== false && $statement->rowCount() === 1;
    }

    /** Release a failed reservation so a later edit can retry it. */
    public function releaseSourceMessageAction(string $actionType, string $payload): void
    {
        $this->db->delete('bot_edited_message_actions', [
            'action_hash' => $this->sourceMessageActionHash($actionType, $payload),
        ]);
    }

    private function sourceMessageActionHash(string $actionType, string $payload): string
    {
        return hash('sha256', json_encode([
            'action' => $actionType,
            'bot_name' => $this->botName,
            'chat_id' => (string)$this->chatId,
            'source_message_id' => (string)$this->messageId,
            'payload' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function sendToDev($message, $originalUrl = null)
    {
        if (empty($this->config['developerNoticeRecipient'])) { return; }
        $chat = $this->incomingMessage->data['message']['chat'] ?? [];
        $messageId = $this->incomingMessage->data['message']['message_id'] ?? '';
        
        $chatLinkHtml = StringsHelper::formatTelegramChatLink($chat, $messageId);
        
        $text = "<b>Developer Alert</b>\n";
        $text .= "From Chat: " . $chatLinkHtml . "\n";
        
        if ($originalUrl) {
            $text .= "URL: " . htmlspecialchars($originalUrl) . "\n";
        }
        $text .= "Message: " . htmlspecialchars($message);
        
        $this->sendMessage($text, ['chatId' => (int)$this->config['developerNoticeRecipient'], 'parse_mode' => 'html']);
    }

    public function sendDocument($path, $param = [])
    {
        $post = ['chat_id' => $param['chatId'] ?? $this->chatId];
        if(!empty($param['reply_to_message_id'])) {
            $post['reply_to_message_id'] = $param['reply_to_message_id'];
        } elseif(!empty($param['reply']) && (string)$post['chat_id'] === (string)$this->chatId) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        if(!empty($param['caption'])) {
            $post['caption'] = $param['caption'];
        }
        if(!empty($param['parse_mode'])) {
            $post['parse_mode'] = $param['parse_mode'];
        }
        $post['document'] = new CurlFile(
            $path,
            (string)($param['mime_type'] ?? ''),
            (string)($param['filename'] ?? basename((string)$path))
        );
        $url = $this->urlBase."/sendDocument";
        return $this->send($url, $this->withTopic($post, $param));
    }

    public function sendPhoto($path, $param = [])
    {
        $post = ['chat_id' => $param['chatId'] ?? $this->chatId];
        if(!empty($param['reply']) && (string)$post['chat_id'] === (string)$this->chatId) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        if(!empty($param['caption'])) {
            $post['caption'] = $param['caption'];
        }
        if(!empty($param['parse_mode'])) {
            $post['parse_mode'] = $param['parse_mode'];
        }
        $post['photo'] = new CurlFile($path);
        $url = $this->urlBase."/sendPhoto";
        $response = $this->send($url, $this->withTopic($post, $param));
        if (!empty($response['ok']) && !empty($response['result']['message_id'])) {
            $this->rememberOriginalImage(
                (int)$response['result']['message_id'],
                (string)$path,
                (string)($param['source_kind'] ?? OriginalMediaRepository::inferSourceKind((string)$path)),
                $post['chat_id']
            );
        }
        return $response;
    }

    public function runModule($moduleName, $params = [])
    {
        foreach ($this->modules as $module) {
            if ($module->getName() === $moduleName) {
                // Check simple permission? Or assume internal calls are safe/checked by caller?
                // ChatActions logic implies it decides when to run it.
                // But we can check enabled status just in case.
                // if ($module->isEnabledForUser($this->userId)) { // Optional
                     $this->function = $moduleName; 
                     $module->handle($this->incomingMessage, $params);
                     return true;
                // }
            }
        }
        return false;
    }

    public function sendVideo($video, $param = [])
    {
        $post = ['chat_id' => $param['chatId'] ?? $this->chatId];
        if(!empty($param['reply']) && (string)$post['chat_id'] === (string)$this->chatId) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        if(!empty($param['caption'])) {
            $post['caption'] = $param['caption'];
        }
        if(!empty($param['parse_mode'])) {
            $post['parse_mode'] = $param['parse_mode'];
        }
        if(!empty($param['width'])) {
            $post['width'] = $param['width'];
        }
        if(!empty($param['height'])) {
            $post['height'] = $param['height'];
        }
        if(!empty($param['duration'])) {
            $post['duration'] = $param['duration'];
        }
        if(!empty($param['supports_streaming'])) {
            $post['supports_streaming'] = $param['supports_streaming'];
        }
        if (filter_var($video, FILTER_VALIDATE_URL)) {
            $post['video'] = $video;
        } else {
            $post['video'] = new CurlFile($video);
        }

        $url = $this->urlBase."/sendVideo";
        return $this->send($url, $this->withTopic($post, $param));
    }

    // Send one or multiple images in a single message.
    // Telegram limits sendMediaGroup to 10 items, so we split into chunks.
    public function sendImage($paths, $param = [])
    {
        if (is_array($paths)) {
            $count = count($paths);
            if ($count === 0) return;
            if ($count === 1) {
                return $this->sendPhoto($paths[0], $param);
            }
            // Split into chunks of 10 (Telegram sendMediaGroup limit)
            $chunks = array_chunk($paths, 10);
            foreach ($chunks as $idx => $chunk) {
                $chunkParam = $param;
                // Caption only on the first chunk
                if ($idx > 0) {
                    unset($chunkParam['caption']);
                }
                if (count($chunk) === 1) {
                    $sent = $this->sendPhoto($chunk[0], $chunkParam);
                } else {
                    $sent = $this->sendMediaGroup($chunk, $chunkParam);
                }
                if (empty($sent['ok'])) { return $sent; }
            }
            return $sent;
        } else if (is_string($paths)) {
            return $this->sendPhoto($paths, $param);
        }
    }

    public function sendMediaGroup(array $paths, $param = [])
    {
        $post = ['chat_id' => $param['chatId'] ?? $this->chatId];
        if(!empty($param['reply']) && (string)$post['chat_id'] === (string)$this->chatId) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        $media = [];
        foreach ($paths as $i => $pathData) {
            if (is_array($pathData)) {
                $path = $pathData['path'];
                $type = $pathData['type'] ?? 'photo';
            } else {
                $path = $pathData;
                $type = 'photo';
            }

            $attachName = 'media' . $i;
            $item = [
                'type' => $type,
                'media' => 'attach://' . $attachName,
            ];

            if ($type === 'video') {
                if (!empty($pathData['width'])) $item['width'] = (int)$pathData['width'];
                if (!empty($pathData['height'])) $item['height'] = (int)$pathData['height'];
                if (!empty($pathData['duration'])) $item['duration'] = (int)$pathData['duration'];
                $item['supports_streaming'] = true;
            }

            if ($i === 0 && !empty($param['caption'])) {
                $item['caption'] = $param['caption'];
                if(!empty($param['parse_mode'])) {
                    $item['parse_mode'] = $param['parse_mode'];
                }
            }
            $media[] = $item;
            $post[$attachName] = new CurlFile($path);
        }
        $post['media'] = json_encode($media);
        $url = $this->urlBase . "/sendMediaGroup";
        $response = $this->send($url, $this->withTopic($post, $param));
        if (!empty($response['ok']) && is_array($response['result'] ?? null)) {
            try {
                $this->rememberSentAlbumCaption($response['result'], $post['chat_id']);
            } catch (\Throwable $error) {
                // A failed lookup index must not trigger a duplicate delivery.
                $this->log('Unable to record sent album caption');
            }
            foreach ($response['result'] as $index => $sentMessage) {
                $pathData = $paths[$index] ?? null;
                $path = is_array($pathData) ? ($pathData['path'] ?? null) : $pathData;
                $type = is_array($pathData) ? ($pathData['type'] ?? 'photo') : 'photo';
                if ($type !== 'photo' || !is_string($path) || empty($sentMessage['message_id'])) {
                    continue;
                }
                $sourceKind = is_array($pathData)
                    ? (string)($pathData['source_kind'] ?? OriginalMediaRepository::inferSourceKind($path))
                    : OriginalMediaRepository::inferSourceKind($path);
                $this->rememberOriginalImage((int)$sentMessage['message_id'], $path, $sourceKind, $post['chat_id']);
            }
        }
        return $response;
    }

    // Telegram does not send our own album back as incoming updates.
    // Index only the confirmed caption and its uncaptioned siblings.
    private function rememberSentAlbumCaption(array $messages, int|string $chatId): void
    {
        $first = $messages[0] ?? [];
        $group = (string)($first['media_group_id'] ?? '');
        $caption = (string)($first['caption'] ?? '');
        if ($group === '' || trim($caption) === '' || empty($first['message_id'])
            || (string)($first['chat']['id'] ?? '') !== (string)$chatId) {
            return;
        }
        $siblings = [];
        foreach (array_slice($messages, 1) as $item) {
            if ((string)($item['chat']['id'] ?? '') === (string)$chatId
                && (string)($item['media_group_id'] ?? '') === $group
                && (int)($item['message_id'] ?? 0) > (int)$first['message_id']
                && trim((string)($item['caption'] ?? '')) === '') {
                $siblings[] = (int)$item['message_id'];
            }
        }
        if ($siblings) {
            $this->setState("sent_album:{$chatId}:{$group}", json_encode([
                'caption' => $caption, 'siblings' => $siblings,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }
    }

    public function sentAlbumCaption(string $group, int $messageId): string
    {
        $record = json_decode((string)$this->getState("sent_album:{$this->chatId}:{$group}"), true);
        return in_array($messageId, $record['siblings'] ?? [], true) ? $record['caption'] : '';
    }

    /**
     * @return array{path:string, original_name:string, mime_type:string, file_size:int,
     *               sha256:string, source_kind:string}|null
     */
    public function findOriginalImage(int $messageId): ?array
    {
        try {
            return $this->getOriginalMediaRepository()?->find(
                (string)$this->botName,
                $this->chatId,
                $messageId
            );
        } catch (\Throwable $error) {
            $this->log('Unable to find original image: ' . $error->getMessage());
            return null;
        }
    }

    private function rememberOriginalImage(int $messageId, string $path, string $sourceKind, int|string $chatId): void
    {
        try {
            $repository = $this->getOriginalMediaRepository();
            if ($repository !== null && !$repository->remember(
                (string)$this->botName,
                $chatId,
                $messageId,
                $path,
                $sourceKind
            )) {
                $this->log("Original image was not recorded for message {$messageId}: unsupported path or file.");
            }
        } catch (\Throwable $error) {
            // Telegram has already accepted the photo. Recording failure must
            // not turn a successful delivery into a duplicate retry.
            $this->log("Unable to record original image for message {$messageId}: " . $error->getMessage());
        }
    }

    private function getOriginalMediaRepository(): ?OriginalMediaRepository
    {
        if ($this->originalMediaRepository !== null) {
            return $this->originalMediaRepository;
        }
        if (!isset($this->db) || !isset($this->db->pdo) || !$this->db->pdo instanceof PDO) {
            return null;
        }
        $this->originalMediaRepository = new OriginalMediaRepository(
            $this->db->pdo,
            $this->getDbPrefix(),
            $this->config['runtimeRoot']??__DIR__
        );
        return $this->originalMediaRepository;
    }

    public function sendAudio($audio, $param = [])
    {
        $post = ['chat_id' => $param['chatId'] ?? $this->chatId];
        if(!empty($param['reply']) && (string)$post['chat_id'] === (string)$this->chatId) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        if(!empty($param['caption'])) {
            $post['caption'] = $param['caption'];
        }
        if(!empty($param['parse_mode'])) {
            $post['parse_mode'] = $param['parse_mode'];
        }
        if(!empty($param['title'])) {
            $post['title'] = $param['title'];
        }
        if(!empty($param['performer'])) {
            $post['performer'] = $param['performer'];
        }
        if(!empty($param['duration'])) {
            $post['duration'] = $param['duration'];
        }
        if (filter_var($audio, FILTER_VALIDATE_URL)) {
            $post['audio'] = $audio;
        } else {
            $post['audio'] = new CurlFile(
                $audio,
                (string)($param['mime_type'] ?? ''),
                (string)($param['filename'] ?? basename((string)$audio))
            );
        }

        $url = $this->urlBase."/sendAudio";
        return $this->send($url, $this->withTopic($post, $param));
    }

    public function deleteMessage($chatId, $messageId)
    {
        $post = [
            'chat_id' => $chatId,
            'message_id' => $messageId
        ];
        $url = $this->urlBase . "/deleteMessage";
        $this->send($url, $post);
    }

    /**
     * Schedule message(s) for deletion after a delay.
     * @param int|string $chatId
     * @param array $messageIds  Array of message IDs to delete
     * @param int $delaySeconds  Seconds from now until deletion
     */
    public function scheduleMessageDeletion($chatId, array $messageIds, int $delaySeconds = 600): void
    {
        $due = time() + max(0, $delaySeconds);
        foreach (array_unique($messageIds) as $messageId) {
            $this->scheduleMessageCleanup((int)$chatId, (int)$messageId, $due);
        }
    }

    /**
     * Process pending message deletions for the current chat.
     */
    public function processPendingDeletions(): void
    {
        if (empty($this->chatId)) return;
        $cache = new \kirde\KobametalBot\Helpers\CacheHelper();
        $key = 'pending_deletes_' . $this->chatId;
        $pending = $cache->get($key);
        if (empty($pending)) return;

        $remaining = [];
        foreach ($pending as $item) {
            if (time() >= $item['delete_after']) {
                try {
                    $this->deleteMessage($item['chat_id'], $item['message_id']);
                } catch (\Throwable $e) {
                    // Silently skip if message already deleted
                }
            } else {
                $remaining[] = $item;
            }
        }

        if (!empty($remaining)) {
            $cache->set($key, $remaining, 7200);
        } else {
            $cache->delete($key);
        }
    }

    /**
     * Log bot activity
     */
    public function log($text)
    {
        require_once __DIR__ . '/Helpers/CommandRouter.php';
        $text=Helpers\CommandRouter::redact($text);
		$filename = \kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs') . '/log_' . date("Y-m") . ".txt";
		if (is_array($text) || is_object($text)) {
			$text = print_r($text, true);
		} else {
			$text = (string)$text;
		}
		$log = date("Y-m-d H:i:s") . ';' . $this->userId . ';' . $this->userName . ';' . $this->function . ";bot_name=".$this->botName.";\n" . $text . "\n";
		
		$dir = dirname($filename);
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		file_put_contents($filename, $log, FILE_APPEND);
	}

    /**
     * Check if permissions for a specific function exist.
     */
    public function checkPermissions($function, $userId = null)
    {
        // Updated to support userId check but fallback to $this->settings for current user
        if ($userId && $userId != $this->userId) {
             // Load settings for that user
             $s = $this->getSettings($userId);
             if (isset($s[$function]) && $s[$function] == 1) {
                 return true;
             }
             return false;
        }
        
        $permissionSet = false;
        if (isset($this->settings[$function])) {
            if ($this->settings[$function] == 1) {
                $permissionSet = true;
            }
        }
        return $permissionSet;
    }

    public function setSetting($setting, $value)
    {
        if (!$this->db->has("bot_settings", ["AND" => ["bot_name" => $this->botName, "user_id" => $this->userId, "setting" => $setting]])) {
            $this->db->insert("bot_settings", ["bot_name" => $this->botName, "user_id" => $this->userId, "setting" => $setting, "value" => $value]);
        } else {
            $this->db->update("bot_settings", ["value" => $value], ["AND" => ["bot_name" => $this->botName, "user_id" => $this->userId, "setting" => $setting]]);
        }
    }

    public function getSetting($setting)
    {
        $value = $this->db->get("bot_settings", "value", ["AND" => ["bot_name" => $this->botName, "user_id" => $this->userId, "setting" => $setting]]);
        if ($value) {
            return $value;
        } else {
            return false;
        }
    }
    public function removeSetting($setting)
    {
        $this->db->delete("bot_settings", ["AND" => ["bot_name" => $this->botName, "user_id" => $this->userId, "setting" => $setting]]);
    }
    public function setState($state, $value)
    {
        if (!$this->db->has("bot_state", ["AND" => ["bot_name" => $this->botName, "state" => $state]])) {
            $this->db->insert("bot_state", ["bot_name" => $this->botName, "state" => $state, "value" => $value]);
        } else {
            $this->db->update("bot_state", ["value" => $value], ["AND" => ["bot_name" => $this->botName, "state" => $state]]);
        }
    }

    /**
     * Atomically reserves a use of a costly action in the current chat.
     *
     * @return bool false if this user already used it within the last $seconds
     */
    public function claimCooldown(string $action, int $userId, int $seconds): bool
    {
        $state = "cooldown_{$action}_{$this->chatId}_{$userId}";
        $repository = new Helpers\BotGuardRepository($this->db->pdo, $this->getDbPrefix(), (string)$this->botName);
        return $repository->locked($userId, function () use ($state, $seconds): bool {
            if ((int)$this->getState($state) > time() - $seconds) { return false; }
            $this->setState($state, (string)time());
            return true;
        });
    }

    public function getState($state)
    {
        $value = $this->db->get("bot_state", "value", ["AND" => ["bot_name" => $this->botName, "state" => $state]]);
        if ($value) {
            return $value;
        } else {
            return false;
        }
    }

    public function escapeMarkdownV2($text)
    {
        $special_chars = ['_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!'];
        foreach ($special_chars as $char) {
            $text = str_replace($char, '\\' . $char, $text);
        }
        return $text;
    }

    private function extractUrls($text)
    {
        $pattern = '/\bhttps?:\/\/[^\s]+/i';
        preg_match_all($pattern, $text, $matches);
        return $matches[0] ?? [];
    }

    public function checkMemberStatus($chatId, $userId, ?array &$memberUser = null)
    {
        $url = $this->urlBase . "/getChatMember";
        $post = ['chat_id' => $chatId, 'user_id' => $userId];
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        $response = curl_exec($ch);
        curl_close($ch);
        
        $this->log("checkMemberStatus req: " . json_encode($post) . " res: " . $response);
        
        if ($response) {
            $data = json_decode($response, true);
            if (isset($data['ok']) && $data['ok'] && isset($data['result']['status'])) {
                if (isset($data['result']['user'])) {
                    $u = $data['result']['user'];
                    $memberUser = $u;
                    $newData = [
                        "user_first_name" => $u['first_name'] ?? '',
                        "user_last_name" => $u['last_name'] ?? '',
                        "user_username" => $u['username'] ?? null
                    ];

                    // Do not replace a previously useful profile with a rare,
                    // malformed Telegram response containing no display identity.
                    $hasDisplayIdentity = trim((string)$newData['user_first_name']) !== '' ||
                        trim((string)$newData['user_last_name']) !== '' ||
                        trim((string)($newData['user_username'] ?? '')) !== '';
                    if (!$hasDisplayIdentity) {
                        return $data['result']['status'];
                    }

                    $userWhere = [
                        "AND" => ["bot_name" => $this->botName, "user_id" => $userId]
                    ];
                    if ($this->db->has("bot_users", $userWhere)) {
                        $this->db->update("bot_users", $newData, $userWhere);
                    } else {
                        $this->db->insert("bot_users", array_merge($newData, [
                            "bot_name" => $this->botName,
                            "user_id" => $userId,
                            "reg_date" => Medoo::raw("NOW()")
                        ]));
                    }
                }
                return $data['result']['status'];
            }
        }
        return false;
    }

    public function chatRestriction($reply = true): bool
    {
        if(!in_array($this->chatId, $this->config['unrestrictedChatIds']??[]) && !in_array($this->chatId, $this->adminIds)) {
            if ($reply) $this->sendMessage($this->t('common.restricted'), ['reply' => true]);
            return true;
        }
        return false;
    }

    /**
     * Check if a user is an admin or creator in the given chat.
     */
    public function isAdminInChat($chatId, $userId): bool
    {
        $status = $this->checkMemberStatus($chatId, $userId);
        return in_array($status, ['creator', 'administrator']);
    }

    /**
     * Mute a user in the current chat for a given number of seconds.
     * If seconds < 30, uses sleep + manual unrestrict (Telegram ignores until_date < 30s).
     * If seconds >= 30, sets until_date and Telegram auto-unrestricts.
     * Skips admins/creators to avoid API errors.
     *
     * @param int|string $userId   User ID to mute
     * @param int        $seconds  Duration in seconds
     * @param int|string|null $chatId  Chat ID (defaults to current chat)
     * @return bool  True if mute was applied, false if skipped
     */
    public function muteUser($userId, int $seconds, $chatId = null): bool
    {
        $chatId = $chatId ?? $this->chatId;

        // Don't mute admins or creators
        if ($this->isAdminInChat($chatId, $userId)) {
            $this->log("muteUser: skipping admin/creator $userId in chat $chatId");
            return false;
        }

        // Telegram requires until_date >= 30s, otherwise treats as permanent.
        // We add a safety buffer of 15 seconds to prevent clock skew / network latency from causing a permanent mute.
        $duration = max($seconds, 30) + 15;

        $restrictedPermissions = [
            'can_send_messages' => false,
            'can_send_audios' => false,
            'can_send_documents' => false,
            'can_send_photos' => false,
            'can_send_videos' => false,
            'can_send_video_notes' => false,
            'can_send_voice_notes' => false,
            'can_send_polls' => false,
            'can_send_other_messages' => false,
            'can_add_web_page_previews' => false,
        ];

        $url = $this->urlBase . "/restrictChatMember";
        $post = [
            'chat_id' => $chatId,
            'user_id' => $userId,
            'permissions' => json_encode($restrictedPermissions),
            'until_date' => time() + $duration,
        ];
        $this->send($url, $post);
        $this->log("muteUser: muted $userId for {$duration}s (requested {$seconds}s)");

        return true;
    }

    /**
     * Get the chat's default permissions via getChat API.
     */
    public function getChatDefaultPermissions($chatId): array
    {
        $url = $this->urlBase . "/getChat";
        $response = $this->send($url, ['chat_id' => $chatId]);

        if (!empty($response['ok']) && !empty($response['result']['permissions'])) {
            return $response['result']['permissions'];
        }

        // Fallback: return all-true permissions if getChat fails
        return [
            'can_send_messages' => true,
            'can_send_audios' => true,
            'can_send_documents' => true,
            'can_send_photos' => true,
            'can_send_videos' => true,
            'can_send_video_notes' => true,
            'can_send_voice_notes' => true,
            'can_send_polls' => true,
            'can_send_other_messages' => true,
            'can_add_web_page_previews' => true,
        ];
    }

} // class bot
