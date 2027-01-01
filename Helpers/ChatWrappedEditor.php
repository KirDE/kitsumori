<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\{Bot, ChatGPT};

/** Editorial decisions are references into the local catalogue. Generated prose is never published. */
final class ChatWrappedEditor
{
    public function __construct(#[\SensitiveParameter] private array $config, private ?\Closure $request = null) {}

    public function choose(Bot $bot, int $chat, string $locale, array $candidates, array $data): ?array
    {
        try {
            if (!$candidates || RuntimeConfig::botName($this->config) !== $bot->botName
                || empty($this->config['chatGptApiKey']) || !$bot->chatFeatureEnabled('ai_chat', $chat)) {
                return null;
            }
            $policy = $bot->chatAiPolicy($chat);
            $profile = $bot->themeProfile($chat);
            $prompt = $profile['prompts']['chat_wrapped.txt'] ?? null;
            if (!$policy['enabled'] || !in_array('ai', $profile['modules'], true)
                || !is_string($prompt) || trim($prompt) === '') { return null; }

            $sections = array_values(array_unique(array_column($candidates, 'section')));
            $list = static fn(array $ids) => ['type'=>'array', 'items'=>['type'=>'string', 'enum'=>$ids]];
            $schema = ['type'=>'object', 'additionalProperties'=>false, 'required'=>['order','playful'],
                'properties'=>['order'=>$list(array_keys($candidates)), 'playful'=>$list($sections)]];
            $input = json_encode(['locale'=>$locale, 'messages'=>$data['messages'], 'active_days'=>$data['days'],
                'authors'=>$data['authors'], 'candidates'=>$candidates], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $request = $this->request ?? function ($input, $prompt, $schema, $model) {
                ChatGPT::setApiKey($this->config['chatGptApiKey']);
                return ChatGPT::queryStructured($input, $prompt, $schema, 'chat_wrapped', $model, allowTools: false);
            };
            $result = AiUsage::run($this->config, $chat, static fn() => 'chat_wrapped',
                static fn() => $request($input, $prompt, $schema, $policy['model']));
            if (!is_array($result) || count($result) !== 2) { return null; }
            foreach (['order'=>array_keys($candidates), 'playful'=>$sections] as $field => $allowed) {
                $values = $result[$field] ?? null;
                if (!is_array($values) || !array_is_list($values) || count($values) > count($allowed)
                    || !array_all($values, static fn($v) => in_array($v, $allowed, true))
                    || count(array_unique($values)) !== count($values)) { return null; }
            }
            return $result['order'] ? $result : null;
        } catch (\Throwable) {
            // Disabled AI, exhausted budget and provider errors all leave the local edition intact.
            return null;
        }
    }
}
