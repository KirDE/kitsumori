<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\ChatGPT;
use kirde\KobametalBot\Gemini;
use kirde\KobametalBot\Perplex;
use kirde\KobametalBot\QwenAI;

class AiModule extends Module
{
    const CHATGPT = 'chatgpt';
    const GEMINI = 'gemini';
    const PERPLEX = 'perplex';
    const QWEN = 'qwen';
    
    // Default provider
    const DEFAULT_AI = self::CHATGPT;

    public function __construct(Bot $bot)
    {
        parent::__construct($bot);
        // Initialize AI providers to load their static API keys
        new ChatGPT();
        new Gemini();
        new Perplex();
        new QwenAI();
    }

    public function getName(): string
    {
        return 'ai';
    }

    public function getCommands(): array
    {
        return [];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.ai');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        // Not used for direct command handling
    }

    /**
     * Determine provider class by key or default.
     */
    public function getProviderClass(?string $forcedProvider = null): string
    {
        $policy=$this->bot->chatAiPolicy();
        ChatGPT::setOperationalPolicy($policy);
        if($policy['active']&&!$policy['enabled']) { throw new \RuntimeException('AI is disabled for this destination'); }
        $providerKey = $policy['model'] === \kirde\KobametalBot\Helpers\ChatAiPolicy::LUNA
            ? self::CHATGPT : ($forcedProvider ?? self::DEFAULT_AI);
        switch (strtolower((string)$providerKey)) {
            case 'gemini':
                return 'kirde\\KobametalBot\\Gemini';
            case 'perplex':
                return 'kirde\\KobametalBot\\Perplex';
            case 'qwen':
            case 'qwenai':
                return 'kirde\\KobametalBot\\QwenAI';
            case 'chatgpt':
            default:
                return 'kirde\\KobametalBot\\ChatGPT';
        }
    }

    public function query($prompt, $fixedPrompt = '', ?string $forcedProvider = null, ?string $model = null)
    {
        $this->bot->sendChatAction('typing');
        require_once dirname(__DIR__) . '/Helpers/Localization.php';
        $fixedPrompt .= \kirde\KobametalBot\Helpers\Localization::responseInstruction($this->bot->chatLocale());
        $policy = $this->bot->chatAiPolicy();
        if (!$policy['web_search']) {
            $fixedPrompt .= "\nWeb search and image generation/editing are disabled in this chat. Visual analysis of supplied attachments is allowed; do not claim to browse.";
        }
        $provider = $this->getProviderClass($forcedProvider);
        if ($policy['model'] === \kirde\KobametalBot\Helpers\ChatAiPolicy::LUNA) { $model = $policy['model']; }
        if ($model) {
            return $provider::query($prompt, $fixedPrompt, $model);
        }
        return $provider::query($prompt, $fixedPrompt);
    }

    public function queryWithHistory($prompt, $fixedPrompt, \kirde\KobametalBot\Helpers\HistoryTools $historyTools): string
    {
        $this->bot->sendChatAction('typing');
        require_once dirname(__DIR__) . '/Helpers/Localization.php';
        $fixedPrompt .= \kirde\KobametalBot\Helpers\Localization::responseInstruction($this->bot->chatLocale());
        $policy = $this->bot->chatAiPolicy();
        if (!$policy['web_search']) {
            $fixedPrompt .= "\nWeb search and image generation/editing are disabled in this chat. Visual analysis of supplied attachments is allowed; do not claim to browse.";
        }
        $provider = $this->getProviderClass(self::CHATGPT);
        return $provider::query($prompt, $fixedPrompt, $policy['model'], $historyTools);
    }

    public function queryStructured(
        $prompt,
        $fixedPrompt,
        array $schema,
        string $schemaName,
        ?string $forcedProvider = null,
        ?string $model = null,
        ?\kirde\KobametalBot\Helpers\HistoryTools $historyTools = null
    ): array {
        $this->bot->sendChatAction('typing');
        require_once dirname(__DIR__) . '/Helpers/Localization.php';
        $fixedPrompt .= \kirde\KobametalBot\Helpers\Localization::responseInstruction($this->bot->chatLocale());
        $policy = $this->bot->chatAiPolicy();
        if (!$policy['web_search']) {
            $fixedPrompt .= "\nWeb search and image generation/editing are disabled in this chat. Visual analysis of supplied attachments is allowed; do not claim to browse.";
        }
        $provider = $this->getProviderClass($forcedProvider);
        if ($policy['model'] === \kirde\KobametalBot\Helpers\ChatAiPolicy::LUNA) { $model = $policy['model']; }
        if (!method_exists($provider, 'queryStructured')) {
            return ['error' => 'Provider does not support structured output'];
        }
        if ($provider === 'kirde\\KobametalBot\\ChatGPT' && $historyTools !== null) {
            return $provider::queryStructured($prompt, $fixedPrompt, $schema, $schemaName, $model ?? \kirde\KobametalBot\ChatGPT::CURRENT_MODEL, $historyTools);
        }
        return $model !== null
            ? $provider::queryStructured($prompt, $fixedPrompt, $schema, $schemaName, $model)
            : $provider::queryStructured($prompt, $fixedPrompt, $schema, $schemaName);
    }

    public function uploadImage($image, $prompt = '', $fixedPrompt = '', ?string $forcedProvider = null)
    {
        return $this->uploadMedia($image, 'image/jpeg', 'telegram-image.jpg', $prompt, $fixedPrompt, $forcedProvider);
    }

    public function uploadMedia($bytes, string $mimeType, string $fileName, $prompt = '', $fixedPrompt = '', ?string $forcedProvider = null)
    {
        if (!$this->bot->chatAiPolicy()['image_analysis']) { return $this->bot->t('common.ai_images_disabled'); }
        $this->bot->sendChatAction('typing');
        require_once dirname(__DIR__) . '/Helpers/Localization.php';
        $fixedPrompt .= \kirde\KobametalBot\Helpers\Localization::responseInstruction($this->bot->chatLocale());
        $policy = $this->bot->chatAiPolicy();
        if (!$policy['web_search']) {
            $fixedPrompt .= "\nWeb search and image generation/editing are disabled in this chat. Visual analysis of supplied attachments is allowed; do not claim to browse.";
        }
        $provider = $this->getProviderClass($forcedProvider);
        if ($policy['model'] === ChatGPT::LUNA_MODEL) {
            return $provider::uploadMedia($bytes, $mimeType, $fileName, $prompt, $fixedPrompt, $policy['model']);
        }
        return $provider::uploadMedia($bytes, $mimeType, $fileName, $prompt, $fixedPrompt);
    }

    public function uploadMediaStructured(
        $bytes,
        string $mimeType,
        string $fileName,
        $prompt,
        $fixedPrompt,
        array $schema,
        string $schemaName,
        ?string $forcedProvider = null,
        ?\kirde\KobametalBot\Helpers\HistoryTools $historyTools = null
    ): array {
        if (!$this->bot->chatAiPolicy()['image_analysis']) { return ['error' => $this->bot->t('common.ai_images_disabled')]; }
        $this->bot->sendChatAction('typing');
        require_once dirname(__DIR__) . '/Helpers/Localization.php';
        $fixedPrompt .= \kirde\KobametalBot\Helpers\Localization::responseInstruction($this->bot->chatLocale());
        $policy = $this->bot->chatAiPolicy();
        if (!$policy['web_search']) {
            $fixedPrompt .= "\nWeb search and image generation/editing are disabled in this chat. Visual analysis of supplied attachments is allowed; do not claim to browse.";
        }
        $provider = $this->getProviderClass($forcedProvider);
        if (!method_exists($provider, 'uploadMediaStructured')) {
            return ['error' => 'Provider does not support structured output'];
        }
        if (($provider === 'kirde\\KobametalBot\\ChatGPT' && $historyTools !== null) || $policy['model'] === ChatGPT::LUNA_MODEL) {
            return $provider::uploadMediaStructured($bytes, $mimeType, $fileName, $prompt, $fixedPrompt, $schema, $schemaName, $policy['model'], $historyTools);
        }
        return $provider::uploadMediaStructured(
            $bytes,
            $mimeType,
            $fileName,
            $prompt,
            $fixedPrompt,
            $schema,
            $schemaName
        );
    }

    public function imageCreate($prompt = '', ?string $forcedProvider = null)
    {
        if (!$this->bot->chatAiPolicy()['images']) { return $this->bot->t('common.ai_images_disabled'); }
        $this->bot->sendChatAction('upload_photo');
        $provider = $this->getProviderClass($forcedProvider);
        return $provider::imageCreate($prompt);
    }

    public function imageEdit($images, $prompt = '', ?string $forcedProvider = null)
    {
        if (!$this->bot->chatAiPolicy()['images']) { return $this->bot->t('common.ai_images_disabled'); }
        $this->bot->sendChatAction('upload_photo');
        $provider = $this->getProviderClass($forcedProvider);
        return $provider::imageEdit($images, $prompt);
    }
}
