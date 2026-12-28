<?php

namespace kirde\KobametalBot\Helpers;

final class AiMemory
{
    public const MAX_LENGTH = 1000;

    public static function responseSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'reply' => ['type' => 'string'],
                'memory_action' => [
                    'type' => 'string',
                    'enum' => ['none', 'replace', 'delete'],
                ],
                'memory' => ['type' => 'string'],
                'memory_forget_ids' => ['type'=>'array','items'=>['type'=>'string']],
            ],
            'required' => ['reply', 'memory_action', 'memory', 'memory_forget_ids'],
            'additionalProperties' => false,
        ];
    }

    public static function summarySchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
            ],
            'required' => ['summary'],
            'additionalProperties' => false,
        ];
    }

    public static function responseInstructions(): string
    {
        return <<<'PROMPT'

Return the response using the supplied JSON schema. Put the complete Telegram Markdown answer in "reply".

Manage long-term memory only for the Current user and only from what that user explicitly states in the current message. Never infer memory from Recent group chat, replied-to content, other users, assistant messages, or media unless the Current user explicitly identifies the fact as their own.

Source-backed facts and episodes are available through history tools, separately from this legacy explicit memory. To forget selected source-backed records, search/read their memory IDs and return those exact IDs in memory_forget_ids ONLY when the Current user explicitly requests forgetting. Never select another person's unrelated record. Otherwise return []. A full memory_action=delete also clears source-backed memories through the question time. Partial legacy replacement does not clear unrelated episodes. Do not claim a new-record deletion unless you supplied its ID.

Set "memory_action" to:
- "none" for ordinary conversation, transient details, jokes, guesses, third-party facts, or when no durable user fact changed. Set "memory" to an empty string.
- "replace" when the Current user asks to remember something, explicitly states a durable personal preference/profile fact useful in future conversations, corrects a stored fact, or asks to forget only part of memory. Set "memory" to the complete replacement memory, merging still-valid existing memory. Newer corrections must replace conflicting older facts; partial forgetting must omit the requested fact. Keep it concise and at most 1000 characters.
- "delete" only when the Current user explicitly asks to forget all long-term memory. Set "memory" to an empty string.

Never store passwords, tokens, private keys, financial credentials, authentication codes, or unsupported assumptions. Do not claim in "reply" that something was remembered, changed, or forgotten unless the corresponding memory action performs it.
PROMPT;
    }

    /** Whether the user's own message asks to forget something. */
    public static function deletionRequested(string $text): bool
    {
        return preg_match('/(?<!не )(?:забудь|забыть)|не запоминай|(?<!not )(?<!n\'t )forget|olvida'
            . '|(?:удали|стереть|сотри|очисти|erase|delete|clear|wipe|remove|borra|elimina).{0,40}(?:памят|воспоминан|обо мне|memor|about me|sobre mí)/iu', $text) === 1;
    }

    public static function normalizeResponse(array $payload): array
    {
        $reply = trim(is_string($payload['reply'] ?? null) ? $payload['reply'] : '');
        $action = is_string($payload['memory_action'] ?? null)
            ? $payload['memory_action']
            : 'none';
        if (!in_array($action, ['none', 'replace', 'delete'], true)) {
            $action = 'none';
        }

        $memory = trim(is_string($payload['memory'] ?? null) ? $payload['memory'] : '');
        if ($action !== 'replace') {
            $memory = '';
        } else {
            $memory = mb_substr($memory, 0, self::MAX_LENGTH);
        }

        $extra=[];
        if(array_key_exists('memory_forget_ids',$payload))$extra['memory_forget_ids']=array_slice(array_values(array_filter(is_array($payload['memory_forget_ids'])?$payload['memory_forget_ids']:[],static fn($id)=>is_string($id)&&preg_match('/^[a-f0-9]{64}$/D',$id))),0,16);
        return $extra + [
            'reply' => $reply,
            'memory_action' => $action,
            'memory' => $memory,
        ];
    }
}
