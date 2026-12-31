<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use kirde\KobametalBot\Bot;
use PDO;

/** Annual archive statistics. Content is processed locally, never returned as evidence. */
final class ChatWrappedStats
{
    private ChatWrappedArchive $archive;

    public function __construct(private Bot $bot)
    {
        $this->archive = new ChatWrappedArchive($bot->db->pdo, $bot->getDbPrefix(), $bot->botName,
            (int)explode(':', $bot->botApiToken, 2)[0]);
    }

    public function candidates(int $year): array
    {
        return $this->archive->candidates($year);
    }

    /** A non-null output buffer requests labels for a local, non-AI preview only. */
    public function report(int $chat, int $year, DateTimeZone $storage, DateTimeZone $local, ?array &$preview = null): ?array
    {
        if ($preview !== null) { $preview = []; }
        [$from, $until] = ChatWrappedArchive::bounds($chat,$year,$storage,$local);
        $start = new DateTimeImmutable("$year-01-01 00:00:00", $local);
        $end = $start->modify('+1 year');
        $authors = $days = [];
        $months = array_fill(1, 12, 0);
        $hours = array_fill(0, 24, 0);
        $formats = ['text'=>0, 'visual'=>0, 'stickers'=>0, 'sound'=>0, 'other'=>0];
        $byFormat = $leaders = [];
        $total = $replies = $burst = $peak = 0;
        $lastMinute = $peakMinute = null;
        $profile = $this->bot->themeProfile($chat);
        $moments = new ChatWrappedMoments($profile['modules'], $this->bot->telegramUsername());
        $lexicon = new ChatWrappedLexicon(BotProfile::strings($profile['stats_words'] ?? []));
        $details = new ChatWrappedDetails();
        $findings = new ChatWrappedFindings($lexicon);
        foreach ($this->archive->rows($chat, $from, $until) as
            [$date, $sender, $type, $parent, $id, $content, $recipient, $parentType, $original]) {
            $sender = (int)$sender;
            $findings->event($type, (int)$id);
            $instantFull = (new DateTimeImmutable($date, $storage))->setTimezone($local);
            if (!$this->archive->eligible($sender, $type)) {
                if ($type === 'bot_command' && $this->archive->eligible($sender, 'text')) {
                    $moments->command((string)$content, $sender, (int)$id);
                } elseif ($sender === $this->archive->selfId && $this->archive->eligible((int)$recipient, $parentType)
                    && $this->archive->eligible((int)$recipient, $type)) {
                    $moments->contact((int)$recipient, (int)$id, 'outgoing');
                } else {
                    $moments->event((string)$type, (int)$id, $instantFull);
                }
                continue;
            }
            if ((int)$recipient === $this->archive->selfId && $original && $this->archive->eligible($sender, $parentType)) {
                $moments->contact($sender, (int)$id, 'incoming');
            }

            $minute = substr($date, 0, 16);
            if ($minute !== $lastMinute) {
                $lastMinute = $minute;
                $instant = (new DateTimeImmutable($minute, $storage))->setTimezone($local);
                $day = $instant->format('Y-m-d');
                $month = (int)$instant->format('n');
                $hour = (int)$instant->format('G');
                $burst = 0;
                $photos = 0;
                $speakers = [];
            }
            $origin = $original && $this->archive->eligible((int)$recipient, $parentType)
                ? (new DateTimeImmutable($original, $storage))->setTimezone($local) : null;
            $plain = in_array($type, ['text','rich_message'], true)
                ? StringsHelper::getPlainMessageText((string)$content, $type) : '';
            $details->record((int)$id,$month,$type,(string)$content);
            $moments->record($sender, (int)$id, $type, $plain, $instantFull, (int)$parent, (int)$recipient, $origin);
            $findings->record($sender, (int)$id, $type, (string)$content, $instantFull,
                (int)$parent, (int)$recipient, $origin, $plain);
            if ($type === 'photo') { ++$photos; }
            $speakers[$sender] = true;
            if (++$burst > $peak) {
                $peak = $burst;
                $peakMinute = $instant->format('d.m H:i');
                $peakAuthors = count($speakers);
                $peakPhotos = $photos;
                $peakSource = (int)$id;
                $peakPeople = array_keys(array_slice($speakers, 0, 3, true));
            }
            ++$total;
            $authors[$sender] = true;
            $days[$day] = ($days[$day] ?? 0) + 1;
            ++$months[$month];
            ++$hours[$hour];
            if ((int)$parent > 0) { ++$replies; }
            $format = match ($type) {
                'text', 'rich_message' => 'text',
                'photo', 'animation', 'video', 'video_note' => 'visual',
                'emoji', 'sticker' => 'stickers',
                'voice', 'audio' => 'sound',
                default => 'other',
            };
            ++$formats[$format];
            $count = $byFormat[$format][$sender] = ($byFormat[$format][$sender] ?? 0) + 1;
            if ($count >= 3 && $count >= ($leaders[$format]['count'] ?? 0)) {
                $unique = $count > ($leaders[$format]['count'] ?? 0);
                $leaders[$format] = ['count'=>$count, 'source'=>(int)$id, 'user'=>$unique ? $sender : null];
            }
        }
        if (!$total) { return null; }

        $run = $streak = 0;
        for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
            $run = isset($days[$date->format('Y-m-d')]) ? $run + 1 : 0;
            $streak = max($streak, $run);
        }
        $bestDay = array_search(max($days), $days, true);
        $more = $findings->result();
        foreach ($this->archive->answers($chat,$from,$until) as $reply => [$source,$author,$thread]) {
            $moments->answer($author,$source,$reply,$thread);
        }
        $reactions = $this->archive->reactions($chat, $from, $until, onPost:
            static function (array $row) use ($moments,$storage,$local): void {
                $moments->reaction((new DateTimeImmutable($row['posted'],$storage))->setTimezone($local),
                    (int)$row['n'], (int)$row['user_id'], (int)$row['message_id']);
            });
        $timeline = $moments->result();
        $more['facts'] += $timeline['facts'];
        $more['credits'] += $timeline['credits'];
        $more['diary'] = $timeline['diary'];
        $more['diary']['pictures'] = $this->archive->pictures($chat,$from,$until);
        $more['chronicle'] = array_intersect_key($timeline['chronicle'], array_filter($months));
        $more['alternatives'] = array_intersect_key($timeline['alternatives'], $more['chronicle']);
        foreach ($more['dna']['months'] as $month => $topic) {
            $scene = $more['chronicle'][$month] ?? null;
            if (($scene['rank'][0] ?? 0) < 4 || $scene['kind'] === 'post') {
                if (isset($more['chronicle'][$month])) {
                    $more['alternatives'][$month] = $more['chronicle'][$month];
                    $more['credits']['alt'.$month] = $more['credits']['scene'.$month];
                }
                $more['chronicle'][$month] = ['kind'=>'theme','count'=>$topic['count'],
                    'authors'=>$topic['authors'],'days'=>$topic['days'],'sources'=>[$topic['start'],$topic['end']]];
                $more['credits']['scene'.$month] = $more['credits']['topic'.$month];
            }
        }
        ksort($more['chronicle']);
        if ($preview !== null) {
            $preview = $this->previewLabels($lexicon, $chat, $from, $until, $more['chronicle']);
        }
        $more['credits']['minute'] = $peakPeople;
        $formatLeaders = [];
        foreach ($leaders as $format => $leader) {
            if ($leader['user'] === null) { continue; }
            $more['credits']['format_'.$format] = [$leader['user']];
            unset($leader['user']);
            $formatLeaders[$format] = $leader;
        }
        $more['facts'] += $reactions['awards'];
        $more['reaction_votes'] = $reactions['count'];
        $more['reaction_total'] = $reactions['total'];
        // Older stores without keys can prove votes only. Keep the legacy report field compatible.
        $more['reactions'] = $reactions['total'] ?? $reactions['count'];
        $reaction = $reactions['leader'];
        if ($reaction && $reaction['n'] >= 2) {
            $more['credits']['applause'] = [(int)$reaction['user_id']];
            $more['facts']['applause'] = ['section'=>'events', 'value'=>(int)$reaction['n'],
                'sources'=>[(int)$reaction['message_id']]];
        }
        $first = array_key_first($days);
        $last = array_key_last($days);
        $more['details'] = $details->result($this->archive,$chat,$year,$storage,$local,$first,$last,$months,$reactions);
        return [
            'year'=>$year, 'timezone'=>$local->getName(), 'messages'=>$total,
            'authors'=>count($authors), 'days'=>count($days), 'streak'=>$streak,
            'months'=>$months, 'hours'=>$hours, 'formats'=>$formats, 'format_leaders'=>$formatLeaders, 'replies'=>$replies,
            'peak_hour'=>array_search(max($hours), $hours, true),
            'night'=>array_sum(array_slice($hours, 0, 6)),
            'peak_day'=>$bestDay, 'peak_day_count'=>$days[$bestDay],
            'peak_minute'=>$peakMinute, 'peak_minute_count'=>$peak, 'peak_minute_authors'=>$peakAuthors,
            'peak_minute_photos'=>$peakPhotos, 'peak_source'=>$peakSource,
            'first_day'=>$first, 'last_day'=>$last,
            'partial'=>$first !== "$year-01-01" || $last !== "$year-12-31",
            'span_days'=>(new DateTimeImmutable($first, $local))->diff(new DateTimeImmutable($last, $local))->days + 1,
        ] + $more;
    }

    /** Recheck a bounded set of source messages. Edited or unavailable terms stay anonymous. */
    private function previewLabels(ChatWrappedLexicon $lexicon, int $chat, string $from, string $until, array $episodes): array
    {
        $ids = $lexicon->previewSources();
        foreach ($episodes as $scene) {
            array_push($ids, ...$scene['sources']);
        }
        if (!$ids) { return []; }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->bot->db->pdo->prepare("SELECT message_id, user_id, type, message FROM {$this->archive->table}
            WHERE bot_name=? AND chat_id=? AND date>=? AND date<? AND message_id IN ({$marks})
              AND type IN ('text','rich_message')");
        $query->execute([$this->bot->botName, $chat, $from, $until, ...$ids]);
        $sources = [];
        while ([$id, $user, $type, $content] = $query->fetch(PDO::FETCH_NUM)) {
            if ($this->archive->eligible((int)$user, $type)) {
                $sources[$id] = StringsHelper::getPlainMessageText((string)$content, $type);
            }
        }
        $labels = $lexicon->previewLabels($sources);
        foreach ($episodes as $month => $scene) {
            foreach ($scene['sources'] as $i => $id) {
                $text = ChatWrappedMoments::excerpt($sources[$id] ?? '');
                if ($text !== '') { $labels['scene'.$month][$i] = $text; }
            }
        }
        return $labels;
    }
}
