<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\ModuleRegistry;
use kirde\KobametalBot\IncomingMessage;

require_once __DIR__.'/../Helpers/ModuleRegistry.php';

abstract class Module
{
    protected Bot $bot;

    public function __construct(Bot $bot)
    {
        $this->bot = $bot;
    }

    /**
     * Get the unique name of the module.
     * Used for settings and permissions.
     */
    public function getName(): string
    {
        return ModuleRegistry::installed()->id($this);
    }

    /**
     * Get the list of commands this module handles.
     * e.g., ['/help', '/start']
     */
    public function getCommands(): array
    {
        return ModuleRegistry::installed()->commands($this->getName());
    }

    /**
     * Get the description of the module for help text.
     */
    abstract public function getDescription(): string;

    /**
     * Handle the incoming message.
     * @param IncomingMessage $message
     * @param array $params Command parameters
     */
    abstract public function handle(IncomingMessage $message, array $params): void;

    /**
     * Called on every incoming message before dispatching.
     * Useful for hooks like activity tracking.
     */
    public function preProcess(IncomingMessage $message): void
    {
    }

    /**
     * Check if the module should handle a non-command message.
     * Useful for passive listeners (like Instagram/Spotify links).
     */
    public function shouldHandle(IncomingMessage $message): bool
    {
        return false;
    }

    /**
     * Check if the module is enabled for the specific user.
     * Defaults to true if no settings are found, or follows the bot's logic.
     */
    public function isEnabledForUser(int $userId): bool
    {
        // Default to true to match legacy behavior where most commands were open.
        // Specific modules can override this or check permissions inside handle().
        return true; 
    }

    /** Paid AI requests in private chats need an activated device if the profile says so. */
    protected function requireActivation(): bool
    {
        if ($this->bot->aiAccessAllowed()) { return true; }
        $this->bot->sendMessage($this->bot->t('activation.activation_required'), ['reply' => true]);
        return false;
    }

    /** The same rules as for the other AI text commands: activation and the chat's AI policy. */
    protected function requireAiText(): bool
    {
        if (!$this->requireActivation()) { return false; }
        $policy = $this->bot->chatAiPolicy();
        if (empty($policy['active']) || !empty($policy['enabled'])) { return true; }
        $this->bot->sendMessage($this->bot->t('common.ai_chat_disabled'), ['reply' => true]);
        return false;
    }

    /**
     * Answer recognized callbacks before starting slow work, then return true.
     * Leave unrelated queries unanswered and return false for the next handler.
     * @param string $callbackData The callback_data from the pressed button
     * @param array $callbackQuery The full callback_query object from Telegram
     * @return bool Whether this module handled the callback
     */
    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        return false;
    }
}
