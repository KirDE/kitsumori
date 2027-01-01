<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use kirde\KobametalBot\{Bot, Stats};

/** Build the album and its source index together, from the same chat-scoped facts. */
final class ChatWrappedStories
{
    private array $links = [];

    public function __construct(private Bot $bot, private int $chat, private string $locale) {}

    private function t(string $key, array $params = []): string
    {
        return Localization::text('wrapped.'.$key, $params, $this->locale, $this->bot->languages());
    }

    private static function date(string $date): string
    {
        return substr($date, 8, 2).'.'.substr($date, 5, 2);
    }

    public static function month(string $locale, int $month): string
    {
        return \IntlDateFormatter::formatObject(new DateTimeImmutable("2000-$month-01"), 'LLL', $locale)
            ?: sprintf('%02d', $month);
    }

    private function link(string $section, string $key, int $message): void
    {
        $url = Stats::buildMessageLink($this->chat, $message);
        if ($url) { $this->links[$section][$key] = $url; }
    }

    /** Resolve only shortlisted authors from this partition. Never send names to the editor. */
    private function names(array $facts, array $credits): array
    {
        $ids = array_unique(array_merge(...array_column($facts, 'people'), ...array_values($credits)));
        return self::displayNames($this->bot, $ids);
    }

    public static function displayNames(Bot $bot, array $ids): array
    {
        if (!$ids) { return []; }
        $rows = $bot->db->select('bot_users', ['user_id','user_first_name'], [
            'bot_name'=>$bot->botName, 'user_id'=>array_values($ids),
        ]);
        $names = [];
        foreach ($rows as $row) {
            // Fold decorative alphabets before the card font's script filter can discard them.
            $name = \Normalizer::normalize((string)$row['user_first_name'], \Normalizer::FORM_KC);
            if ($name === false) { continue; }
            // Negative circled and squared A–Z have no Unicode compatibility decomposition.
            $name = preg_replace_callback('/[\x{1F150}-\x{1F169}\x{1F170}-\x{1F189}]/u', static function (array $match): string {
                $code = mb_ord($match[0]);
                return chr(ord('A') + $code - ($code >= 0x1F170 ? 0x1F170 : 0x1F150));
            }, $name) ?? '';
            // Drop remaining overlay marks without splitting words, then collapse decorative separators.
            $name = preg_replace('/\p{M}+/u', '', $name) ?? '';
            $name = trim(preg_replace('/[^\p{Latin}\p{Cyrillic}\p{N}-]+/u', ' ', $name) ?? '');
            $name = trim(mb_substr($name, 0, 20));
            if (preg_match('/\p{L}/u', $name)) { $names[$row['user_id']] = $name; }
        }
        return $names;
    }

    /** Optional credits are kept separate from required award and duet names. */
    private function credits(array $groups, array $names): array
    {
        $credits = [];
        foreach ($groups as $key => $ids) {
            if (in_array($key, ['minute', 'typing'], true)) {
                // Lists can count unnamed participants in the remainder. Ordered roles need both names.
                $ids = array_values(array_intersect($ids, array_keys($names)));
            }
            if ($ids && preg_match('/^(?:scene|alt)[0-9]+$/D', $key)) {
                // Keep the speaker order even when only some display names are usable.
                $pool = array_values(array_unique($ids));
                $labels = array_intersect_key($names, array_flip($pool));
                $counts = array_count_values($labels);
                foreach ($ids as $id) {
                    $label = $labels[$id] ?? '';
                    $credits[$key][] = $label !== '' && $counts[$label] === 1 ? $label
                        : $this->t('speaker', ['n'=>array_search($id, $pool, true) + 1]);
                }
                continue;
            }
            if (!$ids || array_diff_key(array_flip($ids), $names)) { continue; }
            $labels = array_map(static fn($id) => $names[$id], $ids);
            if (count(array_unique($labels)) !== count(array_unique($ids))) { continue; }
            $credits[$key] = $labels;
        }
        return $credits;
    }

    private function participants(array $names, int $total): string
    {
        // Leave room for the localized remainder even with three wide, long display names.
        if (count($names) === 3 && mb_strlen(implode(', ', $names)) > 42) { array_pop($names); }
        $list = implode(', ', $names);
        $more = $total - count($names);
        return $more > 0 ? $this->t('others', ['names'=>$list, 'count'=>$more]) : $list;
    }

    /** Compare evidence within a section. A number of pins is not a measure of how unusual a habit is. */
    private static function priority(string $key, array $fact, int $activeDays): int
    {
        $n = $fact['value'];
        return match ($key) {
            'ambassador','timekeeper','catchline','encorefast','marathonai' => 5,
            'gallery','surge','hub','ovation','cheer','opening' => 4,
            'shift' => 3,
            'curtain','marathon','serial','footnote','sync','signature' => 4,
            'curious','ellipsis','greeter','switch' => 3,
            'quiet' => 1,
            'revival' => $n >= 30 ? 5 : ($n >= 7 ? 3 : 1),
            'ritual' => $n >= 30 || ($n >= 7 && $n * 2 >= $activeDays) ? 5 : ($n >= 7 ? 3 : 1),
            'chain', 'duet' => $n >= 10 ? 4 : 2,
            'magnet' => !empty($fact['solo']) ? 0 : ($n >= 5 ? 3 : 1),
            'typing' => ($fact['params']['users'] ?? 0) >= 3 ? 4 : 2,
            'applause', 'crowd' => $n >= 5 ? 3 : 2,
            'opener', 'owl', 'radio', 'projection' => $n >= 10 ? 3 : 2,
            'pairs', 'bridge', 'regular' => 1,
            default => 0,
        };
    }

    private static function localOrder(array $facts, int $activeDays): array
    {
        $rank = [];
        foreach ($facts as $key => $fact) {
            $rank[$key] = [self::priority($key, $fact, $activeDays), $fact['value']];
        }
        $keys = array_keys($rank);
        usort($keys, static fn($a, $b) => ($rank[$b] <=> $rank[$a]) ?: strcmp($a, $b));
        return $keys;
    }

    private function factRow(string $key, array $fact, int $activeDays): array
    {
        $n = $fact['value'];
        $params = ($fact['params'] ?? []) + ['count'=>$n, 'total'=>$activeDays];
        if ($key === 'switch') {
            foreach (['before','after'] as $field) { $params[$field] = $this->t('kind_'.$params[$field]); }
            foreach (['a','b'] as $field) { $params[$field] = self::month($this->locale,$params[$field]); }
        }
        $heading = match ($key) {
            'shift' => self::month($this->locale,$params['a']).' › '.self::month($this->locale,$params['b']),
            'switch' => $params['a'].' › '.$params['b'],
            'quiet' => $this->t('hours', $params),
            'revival' => $this->t('later', $params),
            'ritual' => $params['time'],
            'marathonai' => $this->t('feature_chat'),
            'crowd', 'applause' => $this->t('people', $params),
            'typing', 'chain' => $this->t('lines', $params),
            'magnet' => $this->t('answers', $params),
            'pairs' => $this->t('pair_count', $params),
            'pins', 'renames', 'topics', 'calls' => $this->t('times', $params),
            default => $n,
        };
        $line = match ($key) {
            'revival' => $n >= 30 ? 'sequel' : 'revival',
            'ritual' => $n >= 30 ? 'clockwork' : 'ritual',
            'magnet' => !empty($fact['solo']) ? 'solo' : 'magnet',
            default => $key,
        };
        return [$heading, $this->t($line, $params)];
    }

    private function phraseStreak(int $days): array
    {
        return [$this->t('phrase_streak', ['count'=>$days]), $this->t('phrase_daily')];
    }

    /** Enrich the private images only, after selection. The index uses fixed labels, never quotations. */
    private function localStories(array $data, #[\SensitiveParameter] array $labels, array $credits,
        array &$pages, array &$overview): void
    {
        $dna = $data['dna'];
        foreach ($dna['months'] as $month => $topic) {
            $key = 'month'.$month;
            if (!isset($labels[$key])) { continue; }
            $overview['topics'][$month] = [$labels[$key], $topic['count']];
            $this->link('calendar', $key, $topic['start']);
        }
        $entries = ['words0'=>$dna['words'][0] ?? null, 'profile0'=>$dna['profile'],
            'phrases1'=>$dna['phrases'][1] ?? null, 'phrases2'=>$dna['phrases'][2] ?? null,
            'words1'=>$dna['words'][1] ?? null];
        foreach ($entries as $key => $entry) {
            if (!$entry || !isset($labels[$key])) { continue; }
            $type = match ($key) {
                'profile0'=>'profile_term', 'words0','words1'=>'local_term', default=>'local_phrase',
            };
            $overview['lexicon'][] = [$labels[$key], $this->t($type, [
                'count'=>$entry['count'], 'users'=>$entry['authors'], 'days'=>$entry['days'],
            ])];
            $this->link('dna', $key, $entry['start']);
            if (count($overview['lexicon']) === 4) { break; }
        }
        if (!isset($labels['phrases0'], $pages['meme'])) { return; }
        $p = $data['meme'];
        $start = self::date($p['first']);
        $pickup = self::date($p['pickup_day']);
        $named = isset($credits['meme'], $credits['pickup']);
        $peak = match (true) {
            $p['peak'] === 1 => 'phrase_even',
            $p['peak_ties'] > 1 => 'phrase_tied',
            default => 'phrase_peak',
        };
        $pages['meme'] = [
            'section'=>'meme', 'title'=>$this->t('quotation', ['quote'=>$labels['phrases0']]),
            'rows'=>[
                [$start.($start === $pickup ? '' : ' – '.$pickup), $named ? $this->t('adoption_named', [
                    'first'=>$credits['meme'][0], 'next'=>$credits['pickup'][0],
                ]) : $this->t('adoption')],
                [$this->t('lines', ['count'=>$p['peak'] === 1 ? $p['count'] : $p['peak']]), $this->t($peak, [
                    'day'=>self::date($p['peak_day']), 'count'=>$p['count'], 'ties'=>$p['peak_ties'],
                ])],
                $p['gap'] === 1 ? $this->phraseStreak($p['days']) : [$this->t('later', ['count'=>$p['gap']]), $named
                    ? $this->t('comeback_named', ['day'=>self::date($p['return_day']), 'name'=>$credits['meme'][1]])
                    : $this->t('return', ['day'=>self::date($p['return_day'])])],
            ],
            'note'=>$this->t('phrase_span', ['users'=>$p['authors'], 'days'=>$p['days'],
                'last'=>self::date($p['last'])]),
        ];
        $this->link('meme', 'pickup', $p['pickup']);
        if ($p['peak'] > 1) { $this->link('meme', 'phrase_peak', $p['peak_source']); }
    }

    private function scenes(array $data, array $credits, #[\SensitiveParameter] array $labels, array &$overview, ?array &$chapters): void
    {
        $size = count($data['chronicle'] ?? []);
        $split = $size > 6 ? intdiv($size - count($overview['lexicon'] ?? []) + 1, 2) : 0;
        if ($split) { $overview['split'] = $split; }
        foreach ($data['chronicle'] ?? [] as $month => $episode) {
            $key = 'scene'.$month;
            $quotes = $labels[$key] ?? [];
            $cast = $credits[$key] ?? [];
            if (isset($labels['replacement'][$month])) {
                // Never attach an alternate's lines to the original speakers after exclusions.
                if (isset($data['alternatives'][$month])) {
                    $episode = $data['alternatives'][$month];
                    $cast = $credits[$labels['replacement'][$month]] ?? [];
                } else {
                    $quotes = [];
                }
            }
            $kind = $episode['kind'];
            if (count($cast) >= 3) { $cast = array_map(static fn($v) => mb_substr($v,0,13),$cast); }
            $date = $episode['day'] ?? self::month($this->locale, $month);
            $params = array_filter($episode, 'is_scalar') + ['from'=>$date, 'day'=>$date];
            $story = $kind;
            $dialogue = in_array($kind,['thread','question','exchange'],true);
            if ($dialogue) {
                $story = match (true) {
                    $episode['elapsed'] >= 1440 => 'delayed',
                    $episode['roundtrip'] => 'circle',
                    $episode['elapsed'] === 0 => 'instant',
                    default => $kind,
                };
            }
            $line = $this->t('scene_'.$story, $params);
            $parts = $expanded = [];
            $summary = $line;
            $end = count($episode['sources'])-1;
            foreach ($episode['sources'] as $i=>$source) {
                $name = $cast[$i] ?? '';
                $part = mb_substr($name,0,10);
                if (isset($quotes[$i])) {
                    $expanded[] = [$name ?: $date,$this->t('quotation',['quote'=>$quotes[$i]]),[$source]];
                    if ($i === 0 || $i === $end || count($quotes) === 1) {
                        $limit = $dialogue || count($quotes) === 1 ? 48 : 25;
                        $quote = mb_strlen($quotes[$i]) > $limit ? mb_substr($quotes[$i],0,$limit-1).'…' : $quotes[$i];
                        $part .= ' '.$this->t('quotation',['quote'=>$quote]);
                    }
                }
                if ($part !== '') { $parts[$i] = trim($part); }
            }
            $detail = implode(!$dialogue ? ' · ' : ($episode['count'] > 3 ? ' … ' : ' › '), $parts);
            if ($dialogue && isset($quotes[0],$quotes[$end])) {
                // In private images give the opening and the reply one line each.
                $line = ($episode['from'] !== $date ? $episode['from'].' · ' : '').$parts[0];
                $detail = ($episode['count'] > 3 ? '… ' : '').
                    ($end === 2 && isset($cast[1]) ? $cast[1].' › ' : '').$parts[$end];
            }
            if ($kind === 'theme' && isset($labels['month'.$month])) {
                $detail = $this->t('quotation',['quote'=>$labels['month'.$month]]).
                    ($cast ? ' · '.implode(' … ',$cast) : '');
            }
            if ($chapters !== null && $expanded) {
                $chapters[] = ['section'=>'talk','title'=>$date.' · '.($kind === 'theme' ? $detail : $this->t('chronicle')),
                    'rows'=>$expanded,'note'=>$summary,'evidence'=>[$key=>$episode['sources']]];
            }
            $overview['scenes'][] = [$date,$line,$detail];
            $section = count($overview['scenes']) <= $split ? 'dna' : 'scenes';
            foreach ($episode['sources'] as $i => $id) { $this->link($section, $month.'-'.($i+1), $id); }
        }
    }

    /** The voice is operator copy for this locale. Only the local renderer can insert names. */
    private function finish(array $data, array $credits, array &$pages, array &$overview, ?array $choice): void
    {
        $profile = $this->bot->themeProfile($this->chat);
        $style = $profile['wrapped'] ?? [];
        $overview['brand'] = ChatWrappedCards::brand($profile, $this->bot->telegramUsername());
        $diary = $data['diary'];
        $rows = [];
        if (isset($diary['command'])) {
            $cmd = $diary['command'];
            $title = $cmd['key'];
            $line = $diary['requests'] === 1 ? $this->t('my_single') :
                $this->t('my_command', ['count'=>$cmd['count'],'total'=>$diary['requests']]);
            $rows[] = [$title,$line];
            $this->link('finale', 'command', $cmd['source']);
        }
        if (isset($diary['answer'])) {
            $reply = $diary['answer'];
            $rows[] = [$credits['answer'][0] ?? $this->t('my_circle'),
                $this->t(isset($credits['answer']) ? 'my_answers' : 'my_dialogues',$reply)];
            $this->link('finale','contact',$reply['source']);
            $this->link('finale','answer',$reply['reply']);
        } elseif (isset($diary['contact'])) {
            $person = $credits['contact'][0] ?? $this->t('my_circle');
            $rows[] = [$person, $this->t(isset($credits['contact']) ? 'my_friend' : 'my_total',
                ['count'=>$diary['contact']['count'],'total'=>$diary['contacts'],
                    'hits'=>array_sum($diary['interactions'])])];
            $this->link('finale','contact',$diary['contact']['source']);
        }
        if (!empty($diary['pictures'])) {
            $kind = array_key_first($diary['pictures']);
            $action = $diary['pictures'][$kind];
            if (count($rows) === 2) { array_shift($rows); unset($this->links['finale']['command']); }
            $rows[] = [$this->t('action_'.$kind),$this->t('my_photos',$action)];
            $this->link('finale','picture',$action['source']);
        }
        if (!$pages && !$rows) {
            $overview['closing'] = $this->t('thanks');
            return;
        }
        if (count($pages) === 6) {
            // Reserve the closing card even at the album limit. Both media winners keep their sources.
            $first = array_values(array_intersect(array_keys($pages), ['gif','sticker']))[0];
            $second = $first === 'gif' ? 'sticker' : 'gif';
            $paired = [];
            foreach ([$first,$second] as $key) {
                $media = $data[$key];
                $leader = $media['leader'];
                $paired[] = [$this->t('kind_'.$key).' · '.$this->t('times',['count'=>$leader['count']]),
                    $this->t('screen', ['authors'=>$leader['authors'],'known'=>$media['identified'],
                        'total'=>$media['total'],'ties'=>$media['ties']])];
            }
            $pages[$first]['rows'] = $paired;
            $pages[$first]['title'] = $this->t('screen_title');
            $pages[$first]['note'] = $this->t('screen_note');
            if (isset($this->links[$second]['debut'])) {
                $this->links[$second]['other_debut'] = $this->links[$second]['debut'];
                unset($this->links[$second]['debut']);
            }
            $this->links[$first] = ($this->links[$first] ?? []) + ($this->links[$second] ?? []);
            unset($pages[$second]);
        }
        if (!$rows && !empty($data['reaction_votes'])) {
            $rows[] = [$data['reaction_votes'], $this->t('ovations')];
        }
        if (count($rows) < 2) {
            $rows[] = [$this->t('lines',['count'=>$data['peak_day_count']]),
                $this->t('my_peak',['date'=>self::date($data['peak_day'])])];
        }
        $rows[] = [$this->t('people',['count'=>$data['authors']]),
            $this->t('my_last',['days'=>$data['days'],'count'=>$data['messages']])];
        $line = $style['voice'][$this->locale] ?? null;
        $pages['finale'] = ['section'=>'finale','title'=>$this->t(!$choice || in_array('finale',$choice['playful'],true)
            ? 'farewell' : 'recap'), 'rows'=>$rows, 'note'=>is_string($line) && trim($line) !== ''
                ? mb_substr(trim($line),0,64) : $this->t('thanks')];
    }

    /** The appendix includes runners-up even if their author already won a main-album award. */
    private function appendChapters(array $data,array $sorted,array $extra,array &$chapters): void
    {
        foreach ($data['diary']['pictures'] ?? [] as $kind=>$item) {
            $extra['bot'][$kind] = [$this->t('action_'.$kind),$this->t('my_photos',$item),[$item['source']]];
        }
        foreach (['command','answer'] as $role) {
            $item = $data['diary'][$role] ?? null;
            if (!$item) { continue; }
            $extra['bot'][$role] = $role === 'command'
                ? [$item['key'],$this->t('my_command',$item+['total'=>$data['diary']['requests']]),[$item['source']]]
                : [$this->t('feature_chat'),$this->t('my_dialogues',$item),[$item['source'],$item['reply']]];
        }
        foreach ($extra as $section=>$items) {
            foreach (array_chunk($items,3,true) as $chunk) {
                $chapters[] = ['section'=>isset($sorted[$section]) ? $section : 'events',
                    'title'=>$sorted[$section]['title'] ?? $this->t($section === 'bot' ? 'recap' : 'detail_title'),
                    'rows'=>array_values($chunk),'note'=>$this->t('archive'),
                    'evidence'=>array_map(static fn($row) => $row[2],$chunk)];
            }
        }
    }

    /** Remove complete stories before resolving any names, editorial choices, reply anchors or links. */
    private function moderate(array &$data, #[\SensitiveParameter] array &$previewLabels, array $exclude): array
    {
        if (!$exclude) { return []; }
        $hidden = [];
        foreach ($exclude as $value) {
            if (preg_match('/^msg([1-9][0-9]*)$/D',$value,$m) && (string)(int)$m[1] === $m[1]) {
                $hidden[(int)$m[1]] = true;
            }
        }
        $allowed = [...array_keys($data['facts']), 'gif','sticker','meme','dna','diary','chronicle','names','details',
            ...array_map(static fn($month) => 'scene'.$month, array_keys($data['chronicle'] ?? []))];
        foreach (array_keys($hidden) as $id) { $allowed[] = 'msg'.$id; }
        if (array_diff($exclude, $allowed)) { throw new \InvalidArgumentException('Unknown Wrapped exclusion'); }
        // An excluded story must not come back as the editor's alternate scene.
        $data['alternatives'] = [];
        if ($hidden) {
            $blocked = static fn($ids) => (bool)array_intersect_key($hidden,array_flip($ids));
            foreach ($data['facts'] as $key => $fact) {
                if ($blocked($fact['sources'])) { $exclude[] = $key; }
            }
            foreach ($data['chronicle'] ?? [] as $month => $scene) {
                if ($blocked($scene['sources'])) { $exclude[] = 'scene'.$month; }
            }
            foreach (['gif','sticker'] as $key) {
                $leader = $data[$key]['leader'];
                if ($leader && $blocked([$leader['start'],$leader['source']])) { $exclude[] = $key; }
            }
            foreach (['command','answer','contact'] as $key) {
                $item = $data['diary'][$key] ?? [];
                if ($blocked([$item['source'] ?? 0,$item['reply'] ?? 0])) { $exclude[] = 'diary'; }
            }
            foreach ($data['diary']['pictures'] ?? [] as $item) {
                if (isset($hidden[$item['source']])) { $exclude[] = 'diary'; }
            }
            foreach (array_filter($data['details'] ?? []) as $key=>$detail) {
                if ($blocked([$detail['source'],...array_values($detail['samples'] ?? [])])) { unset($data['details'][$key]); }
            }
            foreach ($data['format_leaders'] ?? [] as $format => $leader) {
                if (isset($hidden[$leader['source']])) { unset($data['format_leaders'][$format]); }
            }
            if (isset($hidden[$data['peak_source']])) { unset($data['credits']['minute']); }
            $phrase = $data['meme'] ?? [];
            foreach (['start','end','before','return','pickup','peak_source'] as $key) {
                if (isset($hidden[$phrase[$key] ?? 0])) { $exclude[] = 'meme'; }
            }
            // No quotation lookup may surface an excluded message through a second term.
            $previewLabels = [];
        }
        foreach ($exclude as $key) {
            unset($data['facts'][$key]);
            if (str_starts_with($key, 'scene')) { unset($data['chronicle'][(int)substr($key,5)]); }
            if ($key === 'meme') {
                $data['meme'] = null;
                unset($data['facts']['ambassador']);
                $phrase = $previewLabels['phrases0'] ?? null;
                if ($phrase) {
                    foreach ($previewLabels as $label=>$texts) {
                        foreach ((array)$texts as $text) {
                            if (mb_stripos($text,$phrase) !== false) { unset($previewLabels[$label]); break; }
                        }
                    }
                }
            }
            if ($key === 'diary') { unset($data['facts']['marathonai']); }
            if ($key === 'names') { $previewLabels = []; }
            if ($key === 'details') { $data['details'] = []; }
            if ($key === 'diary' || $key === 'chronicle') { $data[$key] = []; }
            if ($key === 'dna') { $previewLabels = []; unset($data['facts']['signature'],$data['facts']['shift'],$data['facts']['opening'],$data['facts']['catchline']); }
            if ($key === 'gif' || $key === 'sticker') { $data[$key]['leader'] = null; }
        }
        return $hidden;
    }

    public function build(array $data, ?ChatWrappedEditor $editor, #[\SensitiveParameter] array $previewLabels = [],
        array $exclude = [], bool $full = false, bool $review = false): array
    {
        $this->links = [];
        $chapters = $full && $editor === null ? [] : null;
        $extra = [];
        $hidden = $this->moderate($data,$previewLabels,$exclude);
        $candidates = [];
        $pages = [];
        $reply = null;
        $names = in_array('names', $exclude, true) ? [] : $this->names($data['facts'], $data['credits'] ?? []);
        $credits = $this->credits($data['credits'] ?? [], $names);
        $overview = [];
        if (isset($credits['minute'])) {
            $overview['minute_names'] = $this->participants($credits['minute'], $data['peak_minute_authors']);
        }
        foreach ($data['format_leaders'] ?? [] as $format => $leader) {
            if (isset($credits['format_'.$format])) {
                $overview['format_names'][$format] = $this->t('format_leader',
                    ['name'=>$credits['format_'.$format][0], 'count'=>$leader['count']]);
                $this->link('formats', $format, $leader['source']);
            }
        }
        foreach (['gif','sticker'] as $key) {
            $ranking = $data[$key];
            $leader = $ranking['leader'];
            if (!$leader || $leader['count'] < 2) { continue; }
            $candidates[$key] = ['section'=>$key, 'value'=>$leader['count'], 'authors'=>$leader['authors'],
                'identified'=>$ranking['identified'], 'total'=>$ranking['total'], 'ties'=>$ranking['ties']];
            $line = $ranking['ties'] > 1 ? 'tie' : 'wins_'.$key;
            $sameDay = $leader['first'] === $leader['last'];
            $dates = self::date($leader['first']).($sameDay ? '' : ' – '.self::date($leader['last']));
            $span = (new DateTimeImmutable($leader['first']))->diff(new DateTimeImmutable($leader['last']))->days + 1;
            $daily = $span >= 3 && $span === $leader['days'];
            $senders = $this->t(($leader['authors'] === 1 ? 'solo_' : 'spread_').$key);
            if (isset($credits[$key])) {
                [$first, $last] = $credits[$key];
                $senders = $this->t($first === $last ? 'bookends' : 'relay', ['first'=>$first, 'last'=>$last]);
            }
            $pages[$key] = ['rows'=>[
                [$this->t('times', ['count'=>$leader['count']]), $this->t($line, ['count'=>$ranking['ties']])],
                [$this->t('people', ['count'=>$leader['authors']]), $senders],
                [$dates, $this->t($sameDay ? 'one_day' : ($daily ? 'daily' : 'observed'), ['count'=>$leader['days']])],
            ], 'note'=>$this->t('identified', ['n'=>$ranking['identified'], 'total'=>$ranking['total'],
                'unique'=>$ranking['unique']])];
            $complete = $ranking['identified'] === $ranking['total'] && $ranking['ties'] === 1;
            $this->link($key, $key === 'gif' && !$complete ? 'example' : $key, $leader['source']);
            if (isset($credits[$key])) { $this->link($key, 'debut', $leader['start']); }
            if ($key === 'gif' && !isset($this->links[$key])) { $reply = $leader['source']; }
        }
        $phrase = $data['meme'];
        if ($phrase) {
            $daily = $phrase['gap'] === 1;
            $candidates['meme'] = ['section'=>'meme', 'value'=>$phrase['count'], 'days'=>$phrase['days'],
                'authors'=>$phrase['authors'], 'gap'=>$phrase['gap']];
            $pages['meme'] = ['rows'=>[
                [$this->t('words', ['count'=>$phrase['words']]),
                    $this->t('echo', ['count'=>$phrase['count'], 'users'=>$phrase['authors']])],
                [self::date($phrase['first']).' – '.self::date($phrase['last']), $this->t('seen', ['count'=>$phrase['days']])],
                $daily ? $this->phraseStreak($phrase['days']) : [$this->t('later', ['count'=>$phrase['gap']]),
                    $this->t($phrase['gap'] >= 30 ? 'encore' : 'return', ['day'=>self::date($phrase['return_day'])])],
            ], 'note'=>$this->t($data['phrase_limit'] ? 'sample' : 'origins')];
            if (isset($credits['meme'])) {
                [$first, $other] = $credits['meme'];
                $pages['meme']['rows'][1][1] = $daily
                    ? $this->t('phrase_bookends', ['first'=>$first, 'last'=>$other])
                    : $this->t('phrase_story', ['first'=>$first, 'back'=>$other, 'count'=>$phrase['days']]);
            }
            $this->link('meme', 'meme', $phrase['start']);
            if (!$daily) {
                if (isset($phrase['before']) && $phrase['before'] !== $phrase['start']) {
                    $this->link('meme', 'before', $phrase['before']);
                }
                $this->link('meme', 'again', $phrase['return']);
            }
            if ($daily || $phrase['return'] !== $phrase['end']) {
                $this->link('meme', 'last', $phrase['end']);
            }
        }

        $rows = [];
        foreach (self::localOrder($data['facts'], $data['days']) as $key) {
            $fact = $data['facts'][$key];
            // Long gaps are routine in a sparse archive.
            if ($key === 'quiet' && $data['days'] * 2 < $data['span_days']) { continue; }
            if (array_diff($fact['people'] ?? [], array_keys($names))) { continue; }
            // With a single pair the named duet already tells the full story.
            if ($key === 'pairs' && $fact['value'] === 1 && isset($rows['duet'])) { continue; }
            $rows[$key] = $this->factRow($key, $fact, $data['days']);
            $candidates[$key] = ['section'=>$fact['section'], 'value'=>$fact['value'],
                'metrics'=>array_filter($fact['params'] ?? [], 'is_int')];
        }
        if (array_filter($data['diary'] ?? [])) {
            $candidates['finale'] = ['section'=>'finale','requests'=>$data['diary']['requests'],
                'contacts'=>$data['diary']['contacts'],'answers'=>$data['diary']['answer']['total'] ?? 0];
        }
        $options = [];
        if ($editor !== null) {
            foreach ($data['chronicle'] ?? [] as $month => $scene) {
                if (!isset($data['alternatives'][$month])) { continue; }
                foreach (['scene'=>$scene,'alt'=>$data['alternatives'][$month]] as $option => $item) {
                    $key = $option.$month.'_'.$item['kind'];
                    $options[$key] = [$month,$option,$item];
                    $candidates[$key] = ['section'=>'chronicle','value'=>$item['count']];
                }
            }
        }
        $choice = $editor?->choose($this->bot, $this->chat, $this->locale, $candidates, $data, $review);
        $order = array_unique(array_merge($choice['order'] ?? [], array_keys($candidates)));
        $draft = $choice['draft'] ?? null;
        if ($draft) { $order = array_unique([$draft['subject'],...$order]); }
        $sorted = [];
        $awarded = $selected = [];
        foreach ($order as $key) {
            if (isset($options[$key])) {
                [$month,$option,$item] = $options[$key];
                if (!isset($selected[$month])) {
                    $selected[$month] = true;
                    $data['chronicle'][$month] = $item;
                    $credits['scene'.$month] = $credits[$option.$month] ?? [];
                }
                continue;
            }
            if ($key === 'finale') { continue; }
            $section = $candidates[$key]['section'];
            if (isset($pages[$section])) {
                $sorted[$section] = $pages[$section];
                continue;
            }
            $fact = $data['facts'][$key];
            $people = array_map(static fn($id) => $names[$id], $fact['people'] ?? []);
            if ($people) { $rows[$key][0] = implode(' + ', $people); }
            // Personalize only after the anonymous editorial step. Missing names keep the fact intact.
            if (isset($credits[$key])) {
                $by = $credits[$key];
                $params = $fact['params'] ?? [];
                $rows[$key][1] = match ($key) {
                    'revival' => $this->t($fact['value'] >= 30 ? 'named_sequel' : 'named_reply',
                        $params + ['first'=>$by[0], 'last'=>$by[1]]),
                    'marathonai' => $this->t('named_marathonai',['first'=>$by[0],'last'=>$by[1],'count'=>$fact['value']]),
                    'applause' => $this->t('named_applause', ['name'=>$by[0]]),
                    'typing' => $this->t('named_typing', $params + ['names'=>$this->participants($by, $params['users'])]),
                    default => $rows[$key][1],
                };
            }
            if ($editor === null && $key === 'shift') {
                $a = $previewLabels['month'.$fact['params']['a']] ?? null;
                $b = $previewLabels['month'.$fact['params']['b']] ?? null;
                if ($a && $b) { $rows[$key][0] .= ' · '.$a.' › '.$b; }
            }
            if ($editor === null && in_array($key,['signature','opening','catchline','ambassador'],true)) {
                $label = $previewLabels[$key === 'ambassador' ? 'phrases0' : $key] ?? null;
                if ($label) { $rows[$key][0] .= ' · '.$this->t('badge_'.$key,['quote'=>$label]); }
            }
            if ($key === 'timekeeper') { $rows[$key][0] .= ' · '.$this->t('badge_clock',$fact['params']); }
            if ($chapters !== null) { $extra[$section][$key] = [...$rows[$key],$fact['sources']]; }
            if (count($sorted[$section]['rows'] ?? []) >= 3) { continue; }
            if ($section === 'awards') {
                $user = $fact['people'][0];
                if (isset($awarded[$user])) { continue; }
                $awarded[$user] = true;
            }
            $sorted[$section]['rows'][] = $rows[$key];
            $this->link($section, $key, $fact['sources'][0]);
            if (isset($fact['sources'][1])) { $this->link($section, $key.'_reply', $fact['sources'][1]); }
        }
        foreach ($sorted as $section => &$page) {
            $fun = !$choice || in_array($section, $choice['playful'], true);
            $page['title'] = $this->t(($fun ? 'fun_' : 'title_').$section);
            $page['section'] = $section;
            $page['note'] ??= $this->t('archive');
        }
        unset($page);
        if ($previewLabels && $editor === null) {
            $this->localStories($data, $previewLabels, $credits, $sorted, $overview);
        }
        if (isset($data['diary'])) {
            $this->scenes($data, $credits, $editor === null ? $previewLabels : [], $overview,$chapters);
            if (!empty($data['details']['text'])) { $overview['ink'] = $this->t('ink',$data['details']['text']); }
            $rx = $data['details']['feedback'] ?? null;
            if ($rx && $rx['total']) {
                $overview['feedback_line'] = $this->t('rx_summary',array_filter($rx,'is_scalar'));
                $this->link('formats','feedback',$rx['source']);
            }
            $details = ChatWrappedDetails::rows($data['details'] ?? [],$this->t(...),$this->locale);
            if ($chapters !== null) {
                $this->appendChapters($data,$sorted,$extra + ['details'=>$details],$chapters);
            }
            // Fill spare album space without evicting an existing story or the closing page.
            $hasMeasurements = !empty($data['details']['voice']['known']) || isset($details['comparison']) || isset($details['edits']);
            if ($sorted && count($sorted) < 5 && $hasMeasurements) {
                $highlights = [];
                foreach (['voice','comparison','edits','emoji','peak'] as $key) {
                    if (!isset($details[$key])) { continue; }
                    $highlights[] = $details[$key];
                    $this->link('details',$key,$details[$key][2][0]);
                    if (count($highlights) === 3) { break; }
                }
                $sorted['details'] = ['section'=>'events','title'=>$this->t('detail_title'),
                    'rows'=>$highlights,'note'=>$this->t('archive')];
            }
            $this->finish($data, $credits, $sorted, $overview, $choice);
        }
        if (!isset($hidden[$data['peak_source']])) {
            $this->link('minute', 'minute', $data['peak_source']);
        }
        if (isset($overview['scenes'])) {
            $this->links['minute'] = $this->links['scenes'] ?? [];
            if (!isset($hidden[$data['peak_source']])) {
                $this->link('formats', 'minute', $data['peak_source']);
            }
        }
        if ($draft) {
            $section = $candidates[$draft['subject']]['section'];
            $sorted[$section]['title'] = $this->t('draft').' · '.$draft['title'];
            $sorted[$section]['note'] = $draft['quip'];
        }
        $sources = [];
        foreach ($chapters ?? [] as $i=>$chapter) {
            $page = 5 + count($sorted) + $i;
            foreach ($chapter['evidence'] as $key=>$ids) {
                $sources[$page][$key] = array_values(array_filter(array_map(
                    fn($id) => Stats::buildMessageLink($this->chat,$id),$ids)));
            }
        }
        return ['chapters'=>$chapters ?? [],'sources'=>$sources,'pages'=>array_values($sorted), 'overview'=>$overview,
            'caption'=>$this->caption($data, array_keys($sorted)),
            'reply'=>$reply, 'edited'=>$choice !== null];
    }

    private function caption(array $data, array $sections): string
    {
        $period = '';
        if (!empty($data['partial'])) {
            $period = ' '.$this->t($data['span_days'] === 1 ? 'period_day' : 'period',
                ['first'=>self::date($data['first_day']), 'last'=>self::date($data['last_day'])]);
        }
        $caption = $this->t('caption', ['year'=>(string)$data['year'], 'period'=>$period]);
        $caption = htmlspecialchars(mb_substr($caption, 0, 220), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (!empty($data['phrase_limit'])) {
            $caption .= "\n".htmlspecialchars($this->t('lexicon_limited'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        $indexLines = $compact = $caption;
        foreach (array_merge(['calendar','dna','minute','formats'], $sections) as $index => $section) {
            $separator = sprintf("\n%02d   ", $index + 1);
            $ordinal = 0;
            foreach ($this->links[$section] ?? [] as $key => $url) {
                $label = match (true) {
                    in_array($section,['minute','dna'],true) && str_contains($key,'-') => self::month($this->locale,(int)$key).'·'.substr($key,-1),
                    $section === 'formats' && $key === 'feedback' => $this->t('proof_feedback'),
                    $section === 'formats' && $key === 'minute' => $this->t('link_minute'),
                    str_ends_with($key,'_reply') && !in_array($key,['duet_reply','revival_reply'],true) => '↳',
                    $section === 'details' => $this->t('proof_'.$key),
                    $section === 'calendar' => self::month($this->locale, (int)substr($key, 5)),
                    $section === 'formats' => $this->t($key),
                    default => $this->t('link_'.$key),
                };
                $label = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $indexLines .= $separator.'<a href="'.$url.'">'.$label.'</a>';
                $short = str_contains($key,'-') ? $key : (string)($ordinal + 1);
                $compact .= ($ordinal ? ' ' : $separator).'<a href="'.$url.'">'.$short.'</a>';
                ++$ordinal;
                $separator = '  ·  ';
            }
        }
        // Telegram counts UTF-16 code units after entity parsing. Keep all evidence, including the final links.
        $length = strlen(mb_convert_encoding(html_entity_decode(strip_tags($indexLines), ENT_QUOTES), 'UTF-16LE', 'UTF-8'));
        return $length <= 2048 ? $indexLines : $compact;
    }
}
