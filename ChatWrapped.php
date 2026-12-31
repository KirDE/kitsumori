<?php

declare(strict_types=1);

namespace kirde\KobametalBot;

use DateTimeZone;
use InvalidArgumentException;
use kirde\KobametalBot\Helpers\{ChatWrappedCards, ChatWrappedEditor, ChatWrappedStats, ChatWrappedStories};
use RuntimeException;

/** One immutable worker identity. Source and destination are always the same group. */
final class ChatWrapped
{
    private ChatWrappedStats $stats;

    public function __construct(private Bot $bot, private string $directory, private array $topics = [],
        private ?ChatWrappedEditor $editor = null, private array $exclude = [])
    {
        $this->stats = new ChatWrappedStats($bot);
        foreach ($topics as $chat => $topic) {
            if (!is_int($chat) || $chat >= 0 || !is_int($topic) || $topic < 1) {
                throw new InvalidArgumentException('Invalid Wrapped topic');
            }
        }
    }

    /** A task may have been disabled after the scheduler queued it. */
    public static function scheduled(#[\SensitiveParameter] array $platform, string $botId): bool
    {
        if (!isset($platform['bots'][$botId])) { return false; }
        $jobs = array_replace($platform['shared']['jobs'] ?? [], $platform['bots'][$botId]['jobs'] ?? []);
        $job = $jobs['chat_wrapped'] ?? false;
        return ($job['script'] ?? null) === 'cli_chat_wrapped.php' && ($job['args'] ?? []) === ['--scheduled'];
    }

    /** Reject unknown and duplicate flags, especially a misspelled single-chat filter. */
    public static function options(array $args): array
    {
        $year = $chat = $mode = null;
        $extra = [];
        foreach ($args as $arg) {
            if ($year === null && preg_match('/^--year=([1-9][0-9]{3})$/D', $arg, $match)) {
                $year = (int)$match[1];
            } elseif ($chat === null && preg_match('/^--chat=(-[1-9][0-9]*)$/D', $arg, $match)
                && (string)(int)$match[1] === $match[1]) {
                $chat = (int)$match[1];
            } elseif (!$extra && preg_match('/^--exclude=([a-z][a-z0-9]*(?:,[a-z][a-z0-9]*)*)$/D', $arg, $match)) {
                $extra['exclude'] = explode(',', $match[1]);
            } elseif ($mode === null && in_array($arg, ['--dry-run','--preview','--preview-full','--preview-ai','--send','--send-all'], true)) {
                $mode = substr($arg, 2);
            } else {
                throw new InvalidArgumentException('Invalid Wrapped arguments');
            }
        }
        if ((in_array($mode, ['send','preview-ai','preview-full'], true) && $chat === null) || ($mode === 'send-all' && $chat !== null)) {
            throw new InvalidArgumentException('Invalid Wrapped destination');
        }
        if ($extra && (!$chat || !in_array($mode, ['preview','preview-full','preview-ai','send'], true))) {
            throw new InvalidArgumentException('Exclusions require one edition');
        }
        return $extra + ['year'=>$year, 'chat'=>$chat, 'mode'=>$mode ?? 'dry-run'];
    }

    public function run(int $year, ?int $chat, string $mode): \Generator
    {
        if (($this->exclude && $chat === null) || $year < 1000 || $year > (int)date('Y') || ($chat !== null && $chat >= 0)
            || !in_array($mode, ['dry-run','preview','preview-full','preview-ai','send','send-all'], true)
            || (in_array($mode, ['send','preview-ai','preview-full'], true) && $chat === null) || ($mode === 'send-all' && $chat !== null)) {
            throw new InvalidArgumentException('Invalid Wrapped request');
        }
        $chats = $chat === null ? $this->stats->candidates($year) : [$chat];
        foreach ($chats as $id) {
            try {
                $result = $this->process($id, $year, $mode);
            } catch (\Throwable $error) {
                // Transport and database exceptions can contain credentials or archive data.
                $result = ['status'=>'failed', 'error'=>$error::class];
            }
            yield $id => $result;
        }
    }

    private function process(int $chat, int $year, string $mode): array
    {
        $key = "chat_wrapped:$year:$chat";
        $publish = in_array($mode, ['send','send-all'], true);
        if ($publish && ($state = $this->bot->getState($key))) {
            return ['status'=>$state === 'sent' ? 'already_sent' : 'uncertain'];
        }
        $settings = $this->bot->chatSettingsRepository();
        $group = $settings->get($chat);
        // Only local non-AI previews may resolve quotations. Keep them out of the report and editor.
        $previewLabels = in_array($mode,['preview','preview-full'],true) ? [] : null;
        $data = $this->stats->report($chat, $year, new DateTimeZone($settings->defaultTimezone()),
            new DateTimeZone($group['timezone']), $previewLabels);
        if (!$data) { return ['status'=>'empty']; }
        $report = ['locale'=>$group['locale']] + $data;
        $report['reactions'] = $data['reaction_total'];
        unset($report['reaction_total'], $report['credits'], $report['diary']['command']['key']);
        foreach (array_keys($report['facts']) as $keyName) { unset($report['facts'][$keyName]['people']); }
        if ($mode === 'dry-run') { return ['status'=>'dry-run', 'report'=>$report]; }
        if ($publish && !$this->canPublish($chat)) { return ['status'=>'unavailable']; }

        $languages = $this->bot->languages();
        $stories = (new ChatWrappedStories($this->bot, $chat, $group['locale']))
            ->build($data, $publish || $mode === 'preview-ai' ? $this->editor : null, $previewLabels ?? [], $this->exclude,
                $mode === 'preview-full', $mode === 'preview-ai');
        $caption = $stories['caption'];
        $cards = new ChatWrappedCards($languages, $group['locale']);
        $paths = $cards->render($data + $stories['overview'], $this->directory, $stories['pages'], $stories['chapters']);
        if (!$publish) {
            return ($mode === 'preview-full' ? ['sources'=>$stories['sources']] : []) + ['status'=>'preview', 'report'=>$report, 'caption'=>$caption, 'files'=>$paths,
                'edited'=>$stories['edited'], 'reply'=>$stories['reply']];
        }
        try {
            // Reserve before the network call. The unique (bot_name, state) key also fences
            // concurrent manual and scheduled jobs. Never retry a lost acknowledgement.
            $scope = ['bot_name'=>$this->bot->botName, 'state'=>$key];
            $db = $this->bot->db;
            if ($db->insert('bot_state', $scope + ['value'=>'pending'])?->rowCount() !== 1) {
                throw new RuntimeException('Reservation failed');
            }
            $response = $this->bot->sendMediaGroup($paths, [
                'chatId'=>$chat, 'message_thread_id'=>$this->topics[$chat] ?? null,
                'has_spoiler'=>true, 'caption'=>$caption, 'parse_mode'=>'HTML', 'temporary_files'=>true,
                'reply_parameters'=>$stories['reply'] && !isset($this->topics[$chat])
                    ? ['message_id'=>$stories['reply'], 'allow_sending_without_reply'=>true] : null,
            ]);
            if (empty($response['ok'])) {
                if (($response['ok'] ?? null) === false && empty($response['delivery_uncertain'])) {
                    $db->delete('bot_state', $scope + ['value'=>'pending']);
                    return ['status'=>'failed'];
                }
                return ['status'=>'uncertain'];
            }
            $messages = $response['result'] ?? null;
            if (!is_array($messages) || count($messages) !== count($paths)
                || !array_all($messages, static fn($m) => ($m['chat']['id'] ?? null) === $chat
                    && ($m['message_id'] ?? 0) > 0)) {
                return ['status'=>'uncertain'];
            }
            if ($db->update('bot_state', ['value'=>'sent'], $scope + ['value'=>'pending'])?->rowCount() !== 1) {
                return ['status'=>'uncertain'];
            }
            return ['status'=>'sent'];
        } finally {
            foreach ($paths as $path) { unlink($path); }
        }
    }

    private function canPublish(int $chat): bool
    {
        $api = $this->bot->telegram();
        $self = (int)explode(':', $this->bot->botApiToken, 2)[0];
        if ($self <= 0) { throw new RuntimeException('Missing bot identity'); }
        $group = $api('getChat', ['chat_id'=>$chat]);
        if (empty($group['ok'])) { return self::verificationFailure($group); }
        if (($group['result']['id'] ?? null) !== $chat
            || !in_array($group['result']['type'] ?? null, ['group','supergroup'], true)) {
            return false;
        }
        $member = $api('getChatMember', ['chat_id'=>$chat, 'user_id'=>$self]);
        if (empty($member['ok'])) { return self::verificationFailure($member); }
        $me = $member['result'];
        if (($me['user']['id'] ?? null) !== $self) { return false; }
        return match ($me['status'] ?? '') {
            'creator', 'administrator' => true,
            'member' => $group['result']['permissions']['can_send_photos'] ?? true,
            'restricted' => !empty($me['is_member']) && !empty($me['can_send_photos']),
            default => false,
        };
    }

    private static function verificationFailure(array $response): bool
    {
        if (in_array($response['error_code'] ?? 0, [400, 403], true)) { return false; }
        throw new RuntimeException('Group verification failed');
    }
}
