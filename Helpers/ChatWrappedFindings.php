<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;

/** Keep evidence for the year's surprises, without building an in-memory copy of the archive. */
final class ChatWrappedFindings
{
    private ChatWrappedMedia $gif;
    private ChatWrappedMedia $sticker;
    private array $phrases = [];
    private bool $limited = false;
    private array $awards = [];
    private array $pairs = [];
    private array $threads = [];
    private array $onlyResponder = [];
    private array $depth = [];
    private array $events = [];
    private array $clock = [];
    private array $crowd = [];
    private array $revival = [];
    private array $credits = [];
    private array $textPeak = [];
    private array $speakers = [];
    private array $writers = [];
    private int $texts = 0;
    private ?string $lastDay = null;
    private ?string $lastMinute = null;
    private int $otherReplies = 0;

    public function __construct()
    {
        $this->gif = new ChatWrappedMedia('animation');
        $this->sticker = new ChatWrappedMedia('sticker');
    }

    private function award(string $key, int $user, int $message): void
    {
        $this->awards[$key][$user] ??= ['value'=>0, 'source'=>$message];
        ++$this->awards[$key][$user]['value'];
    }

    /** Service events have their own counters. They never compete in message or author records. */
    public function event(?string $type, int $id): void
    {
        $key = match ($type) {
            'new_chat_title'=>'renames', 'forum_topic_created'=>'topics',
            'video_chat_started'=>'calls', 'pinned_message'=>'pins', default=>null,
        };
        if ($key === null || $id < 1) { return; }
        $this->events[$key] ??= ['section'=>'events', 'value'=>0, 'sources'=>[$id]];
        ++$this->events[$key]['value'];
    }

    public function record(int $user, int $id, string $type, string $content, DateTimeImmutable $time,
        int $parent, int $recipient, ?DateTimeImmutable $original): void
    {
        $day = $time->format('Y-m-d');
        $minute = $time->format('H:i');
        if ($day !== $this->lastDay) {
            // The archive may start mid-day. Don't give the first entry a morning award.
            if ($this->lastDay !== null) { $this->award('opener', $user, $id); }
            $this->lastDay = $day;
            $this->speakers = [];
            $this->lastMinute = null;
        }
        if (!isset($this->speakers[$user])) { $this->award('regular', $user, $id); }
        $this->speakers[$user] = true;
        if (count($this->speakers) > ($this->crowd['value'] ?? 0)) {
            $this->crowd = ['value'=>count($this->speakers), 'params'=>['day'=>$time->format('d.m')], 'sources'=>[$id]];
        }
        if ($this->lastMinute !== $minute) {
            $this->lastMinute = $minute;
            $this->texts = 0;
            $this->writers = [];
        }
        if ($type === 'animation') {
            $this->gif->add($content, $user, $id, $day);
            $this->award('projection', $user, $id);
        }
        if ($type === 'sticker') { $this->sticker->add($content, $user, $id, $day); }
        if ($type === 'voice') { $this->award('radio', $user, $id); }
        if ($type === 'text' || $type === 'rich_message') {
            if ($time->format('H') < 6) { $this->award('owl', $user, $id); }
            $this->writers[$user] = true;
            ++$this->texts;
            // Photo dumps and one-person monologues aren't conversations.
            if (count($this->writers) >= 2 && $this->texts > ($this->textPeak['value'] ?? 0)) {
                $this->textPeak = ['value'=>$this->texts,
                    'params'=>['time'=>$time->format('d.m H:i'), 'users'=>count($this->writers)], 'sources'=>[$id]];
                $this->credits['typing'] = array_keys(array_slice($this->writers, 0, 3, true));
            }
            $tick = &$this->clock[$minute];
            if (($tick['day'] ?? null) !== $day) {
                $tick = ['day'=>$day, 'value'=>($tick['value'] ?? 0) + 1, 'source'=>$id];
            }
            if ($type === 'text') { $this->phrase($content, $user, $id, $day); }
        }
        if ($original === null || $recipient === $user || $time < $original) { return; }
        ++$this->otherReplies;
        $this->award('bridge', $user, $id);
        $key = min($user, $recipient).':'.max($user, $recipient);
        // A compact tuple keeps the total and one source per direction.
        $this->pairs[$key] ??= [0, 0, 0];
        ++$this->pairs[$key][0];
        $this->pairs[$key][$user < $recipient ? 1 : 2] = $id;
        $this->threads[$parent] = ($this->threads[$parent] ?? 0) + 1;
        // Zero means several people replied. No need to keep a set of users per post.
        $this->onlyResponder[$parent] ??= $user;
        if ($this->onlyResponder[$parent] !== $user) { $this->onlyResponder[$parent] = 0; }
        $this->depth[$id] = ($this->depth[$parent] ?? 1) + 1;
        $days = $original->setTime(0, 0)->diff($time->setTime(0, 0))->days;
        if ($days > ($this->revival['value'] ?? 0)) {
            $this->credits['revival'] = [$recipient, $user];
            $this->revival = ['value'=>$days, 'sources'=>[$parent, $id],
                'params'=>['from'=>$original->format('d.m'), 'to'=>$time->format('d.m')]];
        }
    }

    /** Look for a recurring phrase, never quote arbitrary archive text or forward it to a model. */
    private function phrase(string $text, int $user, int $id, string $day): void
    {
        if (strlen($text) > 280) { return; }
        $phrase = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? '', " .!?"));
        if (!preg_match('/^\p{L}[\p{L} ,\x{2019}\x27-]{10,63}$/uD', $phrase)
            || substr_count($phrase, ' ') < 2) { return; }
        $key = hash('sha256', $phrase, true);
        if (!isset($this->phrases[$key])) {
            // Bound first sightings. Continue counting all later matches for admitted phrases.
            if (count($this->phrases) >= 30000) { $this->limited = true; return; }
            $this->phrases[$key] = "$day:$user:$id";
            return;
        }
        $p = &$this->phrases[$key];
        if (is_string($p)) {
            [$first, $author, $source] = explode(':', $p);
            $p = ['count'=>1, 'authors'=>[$author=>true], 'days'=>1, 'first'=>$first, 'last'=>$first,
                'start'=>(int)$source, 'gap'=>0, 'words'=>substr_count($phrase, ' ') + 1];
        }
        ++$p['count'];
        $p['authors'][$user] = true;
        if ($day !== $p['last']) {
            ++$p['days'];
            $gap = (new DateTimeImmutable($p['last']))->diff(new DateTimeImmutable($day))->days;
            if ($gap > $p['gap']) {
                $p['gap'] = $gap;
                $p['before'] = $p['end'] ?? $p['start'];
                $p['return'] = $id;
                $p['return_day'] = $day;
                $p['return_author'] = $user;
            }
        }
        $p['last'] = $day;
        $p['end'] = $id;
    }

    private function meme(): ?array
    {
        $best = null;
        foreach ($this->phrases as $item) {
            if (is_string($item) || count($item['authors']) < 3 || $item['days'] < 3) { continue; }
            $item['people'] = [array_key_first($item['authors']), $item['return_author']];
            unset($item['return_author']);
            $item['authors'] = count($item['authors']);
            if (!$best || [$item['authors'], $item['days'], $item['count']] >
                [$best['authors'], $best['days'], $best['count']]) {
                $best = $item;
            }
        }
        return $best;
    }

    /** Rank only qualifying evidence. Personal awards require a unique leader. */
    public function result(): array
    {
        $facts = [];
        foreach ($this->awards as $key => $people) {
            $max = max(array_column($people, 'value'));
            $leaders = array_filter($people, static fn($p) => $p['value'] === $max);
            if ($max < 3 || count($leaders) !== 1) { continue; }
            $facts[$key] = ['section'=>'awards', 'value'=>$max, 'people'=>[array_key_first($leaders)],
                'sources'=>[reset($leaders)['source']]];
        }
        foreach ($this->pairs as $key => [$count, $a, $b]) {
            if ($a && $b && $count > ($facts['duet']['value'] ?? 2)) {
                $facts['duet'] = ['section'=>'talk', 'value'=>$count,
                    'people'=>array_map('intval', explode(':', $key)), 'sources'=>[$a, $b]];
            }
        }
        if ($this->depth && ($max = max($this->depth)) >= 4) {
            $facts['chain'] = ['section'=>'talk', 'value'=>$max, 'sources'=>[array_search($max, $this->depth, true)]];
        }
        if ($this->threads && ($max = max($this->threads)) >= 2) {
            // On equal totals prefer a post that brought different people together.
            foreach ($this->threads as $id => $count) {
                if ($count !== $max) { continue; }
                $post ??= $id;
                if ($this->onlyResponder[$id] === 0) { $post = $id; break; }
            }
            $facts['magnet'] = ['section'=>'talk', 'value'=>$max, 'sources'=>[$post],
                'solo'=>$this->onlyResponder[$post] !== 0];
        }
        if (($this->revival['value'] ?? 0) >= 1) { $facts['revival'] = ['section'=>'talk'] + $this->revival; }
        if ($this->otherReplies >= 3) {
            $facts['pairs'] = ['section'=>'talk', 'value'=>count($this->pairs),
                'params'=>['total'=>$this->otherReplies], 'sources'=>[array_key_first($this->threads)]];
        }
        if ($this->textPeak) { $facts['typing'] = ['section'=>'events'] + $this->textPeak; }
        $facts += $this->events;
        foreach ($this->clock as $time => $tick) {
            if ($tick['value'] > ($facts['ritual']['value'] ?? 2)) {
                $facts['ritual'] = ['section'=>'events', 'value'=>$tick['value'], 'params'=>['time'=>$time],
                    'sources'=>[$tick['source']]];
            }
        }
        if (($this->crowd['value'] ?? 0) >= 3) { $facts['crowd'] = ['section'=>'events'] + $this->crowd; }
        $media = ['gif'=>$this->gif->result(), 'sticker'=>$this->sticker->result()];
        $meme = $this->meme();
        $credits = $this->credits;
        foreach (array_keys($media) as $key) {
            $credits[$key] = $media[$key]['leader']['people'] ?? [];
            unset($media[$key]['leader']['people']);
        }
        $credits['meme'] = $meme['people'] ?? [];
        unset($meme['people']);
        return $media + ['meme'=>$meme, 'phrase_limit'=>$this->limited, 'facts'=>$facts, 'credits'=>$credits];
    }
}
