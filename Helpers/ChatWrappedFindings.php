<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;

/** Keep evidence for the year's surprises, without building an in-memory copy of the archive. */
final class ChatWrappedFindings
{
    private ChatWrappedMedia $gif;
    private ChatWrappedMedia $sticker;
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

    public function __construct(private ChatWrappedLexicon $lexicon = new ChatWrappedLexicon())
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
        int $parent, int $recipient, ?DateTimeImmutable $original, #[\SensitiveParameter] ?string $plain = null): void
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
            $this->lexicon->record($plain ?? StringsHelper::getPlainMessageText($content, $type), $user, $id, $time);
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
        $network = [];
        foreach ($this->pairs as $key => [$count, $a, $b]) {
            foreach (explode(':',$key) as $person) {
                $network[$person] ??= ['degree'=>0,'first'=>$a ?: $b];
                ++$network[$person]['degree'];
                $network[$person]['last'] = $b ?: $a;
            }
            if ($a && $b && $count > ($facts['duet']['value'] ?? 2)) {
                $facts['duet'] = ['section'=>'talk', 'value'=>$count,
                    'people'=>array_map('intval', explode(':', $key)), 'sources'=>[$a, $b]];
            }
        }
        if ($network) {
            $max = max(array_column($network,'degree'));
            $hubs = array_filter($network,static fn($u) => $u['degree'] === $max);
            if ($max >= 3 && count($hubs) === 1) {
                $hub = reset($hubs);
                $facts['hub'] = ['section'=>'awards','value'=>$max,'people'=>[array_key_first($hubs)],
                    'sources'=>[$hub['first'],$hub['last']]];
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
        [$dna, $people, $speaker, $speech, $topicAuthors] = $this->lexicon->result();
        $facts += $speech;
        if ($speaker && ($this->crowd['value'] ?? 0) >= 2) {
            $word = $dna['signature'];
            $facts['signature'] = ['section'=>'awards','value'=>$word['count'],'people'=>[$speaker],
                'sources'=>[$word['start'],$word['end']],'params'=>['days'=>$word['days']]];
        }
        $credits = $this->credits + $topicAuthors;
        foreach (array_keys($media) as $key) {
            $credits[$key] = $media[$key]['leader']['people'] ?? [];
            unset($media[$key]['leader']['people']);
        }
        $credits['meme'] = array_slice($people, 0, 2);
        $credits['pickup'] = array_slice($people, 2, 1);
        if ($ambassador = $people[3] ?? null) {
            $facts['ambassador'] = ['section'=>'awards','value'=>$ambassador['count'],'people'=>[$ambassador['author']],
                'sources'=>[$ambassador['source']],'params'=>['total'=>$dna['phrases'][0]['count']]];
        }
        if (isset($dna['shift'])) {
            ['a'=>$a,'b'=>$b] = $dna['shift'];
            $first = $dna['months'][$a];
            $next = $dna['months'][$b];
            $facts['shift'] = ['section'=>'events','value'=>$next['count'],'sources'=>[$first['start'],$next['start']],
                'params'=>['a'=>$a,'b'=>$b,'old'=>$first['count'],'users'=>$next['authors']]];
        }
        return $media + ['meme'=>$dna['phrases'][0] ?? null, 'dna'=>$dna,
            'phrase_limit'=>isset($dna['limit']), 'facts'=>$facts, 'credits'=>$credits];
    }
}
