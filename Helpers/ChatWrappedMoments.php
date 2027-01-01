<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;

/** A single local-year timeline. Keep identifiers for evidence, never message bodies. */
final class ChatWrappedMoments
{
    private array $months = [];
    private array $day = [];
    private array $chains = [];
    private array $questions = [];
    private array $readable = [];
    private array $daily = [];
    private array $rituals = [];
    private array $dialogues = [];
    private array $minute = [];
    private array $habits = [];
    private array $last = [];
    private array $best = [];
    private array $credits = [];
    private array $previous = [];
    private array $commands = [];
    private array $calls = [];
    private array $contacts = [];
    private array $answers = [];
    private array $interactions = [];
    private array $formats = [];

    public function __construct(array $modules, private string $username)
    {
        foreach ($modules as $module) {
            foreach (ModuleRegistry::installed()->commands($module) as $command) {
                $this->commands[$command] = $module;
            }
        }
    }

    /** Count only catalogue tokens, never their arguments. Bare commands are observations, not proof of execution. */
    public function command(#[\SensitiveParameter] string $body, int $user, int $id): void
    {
        $text = CommandRouter::forBot(trim($body), $this->username);
        $key = mb_strtolower(preg_split('/\s+/u', $text ?? '', 2)[0] ?? '');
        if (!isset($this->commands[$key]) || $id <= 0) { return; }
        $this->calls[$key] ??= ['count'=>0, 'source'=>$id, 'module'=>$this->commands[$key]];
        ++$this->calls[$key]['count'];
        if (preg_match('~^/\w+@~u', trim($body))) {
            $this->contact($user, $id, 'addressed');
        }
    }

    public function answer(int $author, int $source, int $reply, int $thread): void
    {
        if ($thread > 0) {
            $dialogue = &$this->dialogues[$thread];
            $dialogue ??= ['n'=>0,'start'=>$source,'author'=>$author];
            ++$dialogue['n'];
            $dialogue['end'] = $reply;
            $dialogue['last'] = $author;
        }
        $this->answers[$author] ??= ['count'=>0,'source'=>$source,'reply'=>$reply];
        ++$this->answers[$author]['count'];
    }

    public function contact(int $user, int $id, string $kind): void
    {
        $this->interactions[$kind] = ($this->interactions[$kind] ?? 0) + 1;
        $this->contacts[$user] ??= ['count'=>0, 'source'=>$id];
        ++$this->contacts[$user]['count'];
    }

    private function episode(DateTimeImmutable $at, string $kind, int $count, array $sources, array $users,
        int $priority, ?DateTimeImmutable $from = null, array $params = []): void
    {
        $month = (int)$at->format('n');
        $context = count(array_filter($sources,fn($id) => isset($this->readable[$id])));
        if (in_array($kind,['gathering','burst'],true)) {
            // These counters describe the whole day/minute. Never prefer an earlier partial count
            // merely because that prefix ended in text.
            $context = 0;
            $priority = isset($this->readable[$sources[0]]) ? $priority + 1 : 1;
        }
        if (!$context && in_array($kind,['thread','exchange','question','sync','serial'],true)) {
            $priority = 1;
        }
        // Prefer scenes that can be told in the speakers' words, including outside reply chains.
        $rank = [$priority + min(2,$context), $kind === 'encorefast' ? -$count : $count];
        if (($this->months[$month][$kind]['rank'] ?? []) >= $rank) { return; }
        $this->months[$month][$kind] = compact('kind','count','sources','rank','users') + [
            'params'=>$params,'day'=>$at->format('d.m'), 'from'=>($from ?? $at)->format('d.m'),
        ];
    }

    public function reaction(DateTimeImmutable $at, int $count, int $user, int $id): void
    {
        if ($count >= 2) { $this->episode($at,'votes',$count,[$id],[$user],$count >= 5 ? 8 : 5); }
    }

    public function event(string $type, int $id, DateTimeImmutable $at): void
    {
        $kind = match ($type) {
            'new_chat_title'=>'rename', 'video_chat_started'=>'call', 'forum_topic_created'=>'topic',
            'pinned_message'=>'pin', default=>null,
        };
        if ($kind && $id > 0) { $this->episode($at, $kind, 1, [$id], [], $kind === 'pin' ? 2 : 5); }
    }

    private function contender(string $key, int $user, int $n, array $sources, array $params = []): void
    {
        $top = $this->best[$key]['value'] ?? 0;
        if ($n < $top) { return; }
        if ($n === $top) {
            if (($this->best[$key]['people'][0] ?? null) !== $user) { $this->best[$key]['tie'] = true; }
            return;
        }
        $this->best[$key] = ['section'=>'awards', 'value'=>$n, 'people'=>[$user]] + compact('sources','params');
    }

    /** Distinguish readable dialogue from a chain of attachments, links or one-word acknowledgements. */
    public static function excerpt(#[\SensitiveParameter] string $text): string
    {
        if (preg_match('~^\s*/|[\x60]~u',$text)) { return ''; }
        $text = preg_replace('~\S*(?:[@#/=_]|\d|\w\.\w)\S*~u',' … ',$text) ?? '';
        $text = preg_replace('/[^\p{Latin}\p{Cyrillic} \p{P}]/u',' ',$text) ?? '';
        $text = trim(preg_replace('/\s+/u',' ',$text) ?? '');
        if (!preg_match('/\p{L}{3}/u',$text)) { return ''; }
        return mb_strlen($text) > 74 ? mb_substr($text,0,73).'…' : $text;
    }

    public function record(int $user, int $id, string $type, #[\SensitiveParameter] string $plain,
        DateTimeImmutable $at, int $parent, int $other, ?DateTimeImmutable $origin): void
    {
        if ($id < 1) { return; }
        $day = (int)$at->format('z');
        $month = (int)$at->format('n');
        $text = in_array($type, ['text','rich_message'], true);
        $date = $at->format('d.m');
        if ($text && mb_strlen($excerpt = self::excerpt($plain)) >= 7) {
            $this->readable[$id] = (int)(preg_match_all('/\p{L}{3,}/u',$excerpt) >= 2);
            if ($this->readable[$id]) {
                $this->episode($at,'post',1,[$id],[$user],mb_strlen($excerpt) >= 24 ? 2 : 1,
                    null,['time'=>$at->format('H:i')]);
            }
        }
        $this->daily[$user][$date] ??= [0,$id];
        ++$this->daily[$user][$date][0];
        if (($this->day['day'] ?? null) !== $day) {
            $this->day = ['day'=>$day,'start'=>$id,'author'=>$user,'count'=>0,'writers'=>[]];
        }
        $this->day['writers'][$user] = true;
        if (++$this->day['count'] >= 3 && count($this->day['writers']) >= 2) {
            $this->episode($at,'gathering',$this->day['count'],[$this->day['start'],$id],[$this->day['author'],$user],2,null,
                ['users'=>count($this->day['writers'])]);
        }
        if ($text) {
            $clock = $at->format('H:i');
            // Most author/minute combinations occur once. Store only day count, last date and first proof.
            $tick = $this->rituals[$clock][$user] ?? null;
            [$days,$lastDay,$firstId] = $tick ? array_values(unpack('vdays/vday/Pid',$tick)) : [0,-1,$id];
            if ($lastDay !== $day) {
                $this->rituals[$clock][$user] = pack('vvP',++$days,$day,$firstId);
                if ($days >= 5) { $this->contender('timekeeper',$user,$days,[$firstId,$id],['time'=>$clock]); }
            }
            $stamp = $at->format('Y-m-d H:i');
            if (($this->minute['stamp'] ?? null) !== $stamp) {
                $this->minute = ['stamp'=>$stamp,'start'=>$id,'author'=>$user,'count'=>0,'writers'=>[]];
            }
            $this->minute['writers'][$user] = true;
            $writers = count($this->minute['writers']);
            if (++$this->minute['count'] >= 4 && $writers > 1) {
                $this->episode($at,'burst',$this->minute['count'],[$this->minute['start'],$id],
                    [$this->minute['author'],$user],6,null,
                    ['users'=>$writers, 'time'=>$at->format('H:i')]);
            }
        }
        $prev = $this->previous;
        $last = $this->last[$user] ?? [];
        $run = $last['run'] ?? 0;
        $start = $last['start'] ?? $id;
        if (($last['day'] ?? -2) !== $day) {
            if (($last['day'] ?? -2) + 1 !== $day) { $run = 0; $start = $id; }
            if (++$run >= 3) { $this->contender('marathon', $user, $run, [$start,$id]); }
        }
        if (!empty($last['bye'])) {
            $seconds = $at->getTimestamp() - $last['at']->getTimestamp();
            if ($seconds >= 0 && $seconds <= 300 && $seconds < ($this->best['encorefast']['value'] ?? 301)) {
                $this->best['encorefast'] = ['section'=>'talk','value'=>$seconds,'people'=>[$user],
                    'sources'=>[$last['id'],$id],'params'=>['time'=>$last['at']->format('d.m H:i:s')]];
                $this->episode($at,'encorefast',$seconds,[$last['id'],$id],[$user,$user],8,$last['at']);
            }
        }
        if (!empty($last['bye']) && $day - $last['day'] >= 2) {
            $this->contender('curtain', $user, $day - $last['day'], [$last['id'],$id],
                ['from'=>$last['date'], 'to'=>$at->format('d.m')]);
            $this->episode($at, 'curtain', $day - $last['day'], [$last['id'],$id], [$user,$user], 6, $last['at']);
        }
        $bye = $text && preg_match('/^(?:всем )?(?:пока(?: всем)?|до завтра|спокойной ночи|до встречи|bye(?: everyone)?|good ?night|see you tomorrow|adiós|hasta mañana|buenas noches)[.!…\s]*$/iuD', trim($plain));
        $this->last[$user] = compact('day','run','start','bye','id') + ['date'=>$at->format('d.m'), 'at'=>$at];

        if ($origin && $other === $user) {
            $this->habit('footnote', $user, $id, $parent);
        } elseif ($origin) {
            // Inherit only a verified chain of replies to other authors. Do not join adjacent posts by time.
            // Store the root, author, timestamp and depth in 28 bytes per reply.
            $path = $this->chains[$parent] ?? null;
            if ($path === null) {
                $root = $parent;
                $depth = 2;
                $author = $other;
                $timestamp = $origin->getTimestamp();
            } else {
                [$root,$author,$timestamp,$depth] = array_values(unpack('Proot/Pauthor/qtime/Vdepth',$path));
                ++$depth;
            }
            $stamp = $origin->setTimestamp($timestamp);
            $this->chains[$id] = pack('PPqV',$root,$author,$timestamp,$depth);
            $kind = isset($this->questions[$root]) ? 'question' : ($depth > 2 ? 'thread' : 'exchange');
            $quality = (int)isset($this->readable[$root]) + (int)isset($this->readable[$id]);
            // Multi-word bookends beat an indefinitely long chain of isolated acknowledgements.
            $substance = ($this->readable[$root] ?? 0) + ($this->readable[$id] ?? 0);
            $this->episode($at, $kind, $depth, $depth > 2 ? [$root,$parent,$id] : [$parent,$id],
                $depth > 2 ? [$author,$other,$user] : [$other,$user], ($depth > 2 ? 4 : 3) + $quality*2 + $substance, $stamp,
                ['elapsed'=>intdiv($at->getTimestamp()-$timestamp,60),'context'=>$quality,
                    'roundtrip'=>$user === $author]);
        }
        $stream = 1;
        $pictures = (int)($type === 'photo');
        $opening = $id;
        $mono = 1;
        $first = $id;
        if ($prev) {
            $elapsed = $at->getTimestamp() - $prev['at']->getTimestamp();
            $hours = intdiv($elapsed, 3600);
            if ($hours >= 12 && $hours > ($this->best['quiet']['value'] ?? 0)) {
                $this->best['quiet'] = ['section'=>'events','value'=>$hours,'sources'=>[$prev['id'],$id],
                    'params'=>['from'=>$prev['at']->format('d.m H:i'),'to'=>$at->format('d.m H:i')]];
            }
            if ($user === $prev['user'] && $elapsed <= 300) {
                $stream += $prev['stream'];
                $pictures += $prev['pictures'];
                $opening = $prev['opening'];
                if ($stream >= 5 && $pictures) {
                    $this->contender('gallery',$user,$stream,[$opening,$id],['photos'=>$pictures]);
                    $this->episode($at,'gallery',$stream,[$opening,$id],[$user,$user],8,null,['photos'=>$pictures]);
                }
            }
            if ($text && $prev['text'] && $user === $prev['user'] && $elapsed <= 300) {
                $mono = $prev['mono'] + 1;
                $first = $prev['first'];
                if ($mono >= 4) {
                    $this->contender('serial', $user, $mono, [$first,$id]);
                    $this->episode($at, 'serial', $mono, [$first,$id], [$user,$user], 4);
                }
            }
            if ($elapsed === 0 && $user !== $prev['user'] && $text && $prev['text']) {
                $this->episode($at, 'sync', 2, [$prev['id'],$id], [$prev['user'],$user], 6);
                $this->best['sync'] ??= ['section'=>'talk','value'=>2,'people'=>[$prev['user'],$user],
                    'params'=>['time'=>$at->format('d.m H:i:s')], 'sources'=>[$prev['id'],$id]];
            }
        }
        $this->previous = compact('at','id','user','mono','first','text','stream','pictures','opening');
        if ($text && preg_match('/[?？]\s*$/u', $plain)) {
            $this->questions[$id] = true;
            $this->habit('curious', $user, $id);
        }
        if ($text && preg_match('/(?:\.{3}|…)\s*$/u', $plain)) { $this->habit('ellipsis', $user, $id); }
        if ($text && preg_match('/^\s*(?:привет|доброе утро|hola|buenos días|hello|good morning)\b/iu', $plain)) {
            $this->habit('greeter', $user, $id);
        }
        $kind = match ($type) {
            'animation'=>'gif', 'photo'=>'photo', 'voice'=>'voice', 'audio'=>'audio',
            'sticker'=>'sticker', default=>null,
        };
        if ($kind) {
            $slot = &$this->formats[$month][$kind];
            $slot ??= ['count'=>0,'start'=>$id,'at'=>$at];
            $this->episode($at, $kind, ++$slot['count'], array_values(array_unique([$slot['start'],$id])), [], 3, $slot['at']);
        }
    }

    private function habit(string $key, int $user, int $id, int $parent = 0): void
    {
        $item = &$this->habits[$key][$user];
        $item ??= ['count'=>0,'first'=>$id];
        if (++$item['count'] >= 3) {
            $this->contender($key, $user, $item['count'], [$parent ?: $item['first'],$id]);
        }
    }

    public function result(): array
    {
        foreach ($this->daily as $user=>$dates) {
            if (count($dates) < 4) { continue; }
            $counts = array_column($dates,0);
            sort($counts);
            $n = count($counts);
            $baseline = ($counts[intdiv($n-1,2)] + $counts[intdiv($n,2)]) / 2;
            foreach ($dates as $date=>[$n,$id]) {
                if ($n >= max(10,4*$baseline)) {
                    $this->contender('surge',$user,$n,[$id],['day'=>$date,'usual'=>$baseline]);
                }
            }
        }
        foreach ($this->dialogues as $dialogue) {
            if ($dialogue['n'] <= ($this->best['marathonai']['value'] ?? 2)) { continue; }
            $this->best['marathonai'] = ['section'=>'talk','value'=>$dialogue['n'],
                'sources'=>[$dialogue['start'],$dialogue['end']]];
            $this->credits['marathonai'] = [$dialogue['author'],$dialogue['last']];
        }
        $previous = null;
        foreach ($this->formats as $month => $formats) {
            $counts = array_column($formats, 'count');
            $leaders = array_keys(array_filter($formats, static fn($v) => $v['count'] === max($counts)));
            if (count($leaders) !== 1 || max($counts) < 3) { continue; }
            $kind = $leaders[0];
            $current = $formats[$kind] + compact('month','kind');
            if ($previous && $kind !== $previous['kind']) {
                $this->best['switch'] = ['section'=>'events', 'value'=>$current['count'],
                    'sources'=>[$previous['start'],$current['start']], 'params'=>[
                        'before'=>$previous['kind'], 'after'=>$kind, 'a'=>$previous['month'],'b'=>$month,
                        'old'=>$previous['count']]];
            }
            $previous = $current;
        }
        $facts = array_filter($this->best, static fn($entry) => empty($entry['tie']));
        ksort($this->months);
        $chronicle = $alternatives = $seen = [];
        $previousFamily = null;
        $family = static fn($kind) => in_array($kind,['thread','question','exchange'],true) ? 'dialogue' : $kind;
        foreach ($this->months as $month => $candidates) {
            $score = static function ($e) use ($seen,$family,$previousFamily) {
                $category = $family($e['kind']);
                $repeat = $seen[$category] ?? 0;
                // Keep a useful exchange ahead of bare totals even late in the year.
                $floor = ($e['params']['context'] ?? 0) === 2 ? 4 : 0;
                $penalty = min(6,2*$repeat) + ($category === $previousFamily ? 4 : 0);
                return [max($floor,$e['rank'][0] - $penalty),-$repeat,$e['rank'][1]];
            };
            uasort($candidates, static fn($a,$b) => $score($b) <=> $score($a));
            foreach (array_slice(array_values($candidates),0,2) as $i => $episode) {
                $this->credits[($i ? 'alt' : 'scene').$month] = $episode['users'];
                $params = $episode['params'];
                unset($episode['users'],$episode['params']);
                if ($i) { $alternatives[$month] = $episode + $params; }
                else {
                    $chronicle[$month] = $episode + $params;
                    $previousFamily = $category = $family($episode['kind']);
                    $seen[$category] = ($seen[$category] ?? 0) + 1;
                }
            }
        }
        $diary = ['interactions'=>$this->interactions,'contacts'=>count($this->contacts),
            'requests'=>array_sum(array_column($this->calls,'count'))];
        uasort($this->calls, static fn($a,$b) => $b['count'] <=> $a['count']);
        if ($this->calls) { $diary['command'] = ['key'=>array_key_first($this->calls)] + reset($this->calls); }
        if ($this->answers) {
            uasort($this->answers, static fn($a,$b) => $b['count'] <=> $a['count']);
            $this->credits['answer'] = [array_key_first($this->answers)];
            $diary['answer'] = reset($this->answers) + ['total'=>array_sum(array_column($this->answers,'count')),
                'users'=>count($this->answers)];
        }
        if ($this->contacts) {
            uasort($this->contacts, static fn($a,$b) => $b['count'] <=> $a['count']);
            $this->credits['contact'] = [array_key_first($this->contacts)];
            $diary['contact'] = reset($this->contacts);
        }
        return ['facts'=>$facts,'credits'=>$this->credits,'chronicle'=>$chronicle,'alternatives'=>$alternatives,'diary'=>$diary];
    }
}
