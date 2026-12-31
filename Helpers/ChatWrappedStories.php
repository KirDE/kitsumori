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
        if (!$ids) { return []; }
        $rows = $this->bot->db->select('bot_users', ['user_id','user_first_name'], [
            'bot_name'=>$this->bot->botName, 'user_id'=>array_values($ids),
        ]);
        $names = [];
        foreach ($rows as $row) {
            $name = trim(preg_replace('/[^\p{Latin}\p{Cyrillic}\p{N} -]+/u', ' ', (string)$row['user_first_name']) ?? '');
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
        $heading = match ($key) {
            'revival' => $this->t('later', $params),
            'ritual' => $params['time'],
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

    public function build(array $data, ?ChatWrappedEditor $editor, #[\SensitiveParameter] array $previewLabels = []): array
    {
        $this->links = [];
        $candidates = [];
        $pages = [];
        $reply = null;
        $names = $this->names($data['facts'], $data['credits'] ?? []);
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
            if (array_diff($fact['people'] ?? [], array_keys($names))) { continue; }
            // With a single pair the named duet already tells the full story.
            if ($key === 'pairs' && $fact['value'] === 1 && isset($rows['duet'])) { continue; }
            $rows[$key] = $this->factRow($key, $fact, $data['days']);
            $candidates[$key] = ['section'=>$fact['section'], 'value'=>$fact['value'],
                'metric'=>implode(' ', $rows[$key])];
        }
        $choice = $editor?->choose($this->bot, $this->chat, $this->locale, $candidates, $data);
        $order = array_unique(array_merge($choice['order'] ?? [], array_keys($candidates)));
        $sorted = [];
        $awarded = [];
        foreach ($order as $key) {
            $section = $candidates[$key]['section'];
            if (isset($pages[$section])) {
                $sorted[$section] = $pages[$section];
                continue;
            }
            $fact = $data['facts'][$key];
            if (count($sorted[$section]['rows'] ?? []) >= 3) { continue; }
            if ($section === 'awards') {
                $user = $fact['people'][0];
                if (isset($awarded[$user])) { continue; }
                $awarded[$user] = true;
            }
            $people = array_map(static fn($id) => $names[$id], $fact['people'] ?? []);
            if ($people) { $rows[$key][0] = implode(' + ', $people); }
            // Personalize only after the anonymous editorial step. Missing names keep the fact intact.
            if (isset($credits[$key])) {
                $by = $credits[$key];
                $params = $fact['params'] ?? [];
                $rows[$key][1] = match ($key) {
                    'revival' => $this->t($fact['value'] >= 30 ? 'named_sequel' : 'named_reply',
                        $params + ['first'=>$by[0], 'last'=>$by[1]]),
                    'applause' => $this->t('named_applause', ['name'=>$by[0]]),
                    'typing' => $this->t('named_typing', $params + ['names'=>$this->participants($by, $params['users'])]),
                    default => $rows[$key][1],
                };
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
        $this->link('minute', 'minute', $data['peak_source']);
        return ['pages'=>array_values($sorted), 'overview'=>$overview, 'caption'=>$this->caption($data, array_keys($sorted)),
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
        foreach (array_merge(['calendar','dna','minute','formats'], $sections) as $index => $section) {
            $separator = sprintf("\n%02d   ", $index + 1);
            foreach ($this->links[$section] ?? [] as $key => $url) {
                $label = match ($section) {
                    'calendar' => self::month($this->locale, (int)substr($key, 5)),
                    'formats' => $this->t($key),
                    default => $this->t('link_'.$key),
                };
                $label = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $next = $caption.$separator.'<a href="'.$url.'">'.$label.'</a>';
                if (strlen(mb_convert_encoding(strip_tags($next), 'UTF-16LE', 'UTF-8')) <= 2048) {
                    $caption = $next;
                    $separator = '  ·  ';
                }
            }
        }
        return $caption;
    }
}
