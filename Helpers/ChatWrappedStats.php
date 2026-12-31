<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use kirde\KobametalBot\{Bot, Stats};
use PDO;

/** Annual archive statistics. Content is processed locally, never returned as evidence. */
final class ChatWrappedStats
{
    private const EXCLUDED_TYPES = [...Bot::SERVICE_EVENT_TYPES, 'bot_command', 'community_chat_joined', '', '0'];
    private PDO $db;
    private string $table;
    private int $selfId;

    public function __construct(private Bot $bot)
    {
        $prefix = $bot->getDbPrefix();
        if (!preg_match('/^[a-zA-Z0-9_]*$/D', $prefix)) {
            throw new \InvalidArgumentException('Invalid database prefix');
        }
        $this->db = $bot->db->pdo;
        $this->table = "`{$prefix}bot_messages`";
        $this->selfId = (int)explode(':', $bot->botApiToken, 2)[0];
    }

    /** Negative archive IDs are candidates only. Delivery verifies type and current membership. */
    public function candidates(int $year): array
    {
        // Allow for different calendar boundaries in the storage and chat zones.
        $query = $this->db->prepare("SELECT DISTINCT chat_id FROM {$this->table}
            WHERE bot_name=? AND chat_id<0 AND date>=? AND date<? ORDER BY chat_id");
        $query->execute([$this->bot->botName, ($year - 1).'-12-30', ($year + 1).'-01-03']);
        return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    /** A non-null output buffer requests labels for a local, non-AI preview only. */
    public function report(int $chat, int $year, DateTimeZone $storage, DateTimeZone $local, ?array &$preview = null): ?array
    {
        if ($preview !== null) { $preview = []; }
        if ($chat >= 0 || $year < 1000 || $year > 9998) {
            throw new \InvalidArgumentException('Invalid group or year');
        }
        $start = new DateTimeImmutable("$year-01-01 00:00:00", $local);
        $end = $start->modify('+1 year');
        $from = $start->setTimezone($storage)->format('Y-m-d H:i:s');
        $until = $end->setTimezone($storage)->format('Y-m-d H:i:s');
        $authors = $days = [];
        $months = array_fill(1, 12, 0);
        $hours = array_fill(0, 24, 0);
        $formats = ['text'=>0, 'visual'=>0, 'stickers'=>0, 'sound'=>0, 'other'=>0];
        $byFormat = $leaders = [];
        $total = $replies = $burst = $peak = 0;
        $lastMinute = $peakMinute = null;
        $lexicon = new ChatWrappedLexicon(BotProfile::strings($this->bot->themeProfile($chat)['stats_words'] ?? []));
        $findings = new ChatWrappedFindings($lexicon);
        foreach ($this->rows($chat, $from, $until) as
            [$date, $sender, $type, $parent, $id, $content, $recipient, $parentType, $original]) {
            $sender = (int)$sender;
            $findings->event($type, (int)$id);
            if (!$this->eligible($sender, $type)) { continue; }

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
            $origin = $original && $this->eligible((int)$recipient, $parentType)
                ? (new DateTimeImmutable(substr($original, 0, 16), $storage))->setTimezone($local) : null;
            $findings->record($sender, (int)$id, $type, (string)$content, $instant,
                (int)$parent, (int)$recipient, $origin);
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
        if ($preview !== null) {
            $preview = $this->previewLabels($lexicon, $chat, $from, $until);
        }
        $more['credits']['minute'] = $peakPeople;
        $formatLeaders = [];
        foreach ($leaders as $format => $leader) {
            if ($leader['user'] === null) { continue; }
            $more['credits']['format_'.$format] = [$leader['user']];
            unset($leader['user']);
            $formatLeaders[$format] = $leader;
        }
        $reaction = $this->topReaction($chat, $from, $until);
        if ($reaction) {
            $more['credits']['applause'] = [(int)$reaction['user_id']];
            $more['facts']['applause'] = ['section'=>'events', 'value'=>(int)$reaction['n'],
                'sources'=>[(int)$reaction['message_id']]];
        }
        $first = array_key_first($days);
        $last = array_key_last($days);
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
    private function previewLabels(ChatWrappedLexicon $lexicon, int $chat, string $from, string $until): array
    {
        $ids = $lexicon->previewSources();
        if (!$ids) { return []; }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->db->prepare("SELECT message_id, user_id, type, message FROM {$this->table}
            WHERE bot_name=? AND chat_id=? AND date>=? AND date<? AND message_id IN ({$marks})
              AND type IN ('text','rich_message')");
        $query->execute([$this->bot->botName, $chat, $from, $until, ...$ids]);
        $sources = [];
        while ([$id, $user, $type, $content] = $query->fetch(PDO::FETCH_NUM)) {
            if ($this->eligible((int)$user, $type)) {
                $sources[$id] = StringsHelper::getPlainMessageText((string)$content, $type);
            }
        }
        return $lexicon->previewLabels($sources);
    }

    private function eligible(int $user, ?string $type): bool
    {
        return $user > 0 && $user !== $this->selfId && !Stats::isSystemUserId($user)
            && $type !== null && !in_array($type, self::EXCLUDED_TYPES, true);
    }

    /** Like Stats, count active reactions, never the append-only add/remove ledger. */
    private function topReaction(int $chat, string $from, string $until): ?array
    {
        $table = $this->bot->getDbPrefix().'bot_message_reactions';
        // Apply the same author and type exclusions as the archive scan before ranking.
        $types = implode(',', array_fill(0, count(self::EXCLUDED_TYPES), '?'));
        $excluded = [$this->selfId, Stats::TELEGRAM_SYSTEM_USER_ID];
        $query = $this->db->prepare("SELECT m.message_id, m.user_id, COUNT(DISTINCT r.actor_id) AS n
            FROM `{$table}` r JOIN {$this->table} m
              ON m.bot_name=r.bot_name AND m.chat_id=r.chat_id AND m.message_id=r.message_id
            WHERE r.bot_name=? AND r.chat_id=? AND r.created_at>=? AND r.created_at<?
              AND m.date>=? AND m.date<? AND r.actor_type='user' AND r.actor_id>0
              AND m.message_id>0 AND m.user_id>0 AND m.user_id NOT IN (?,?) AND m.type NOT IN ({$types})
              AND r.actor_id<>m.user_id AND r.actor_id NOT IN (?,?)
            GROUP BY m.message_id, m.user_id HAVING COUNT(DISTINCT r.actor_id)>=2
            ORDER BY n DESC, m.message_id LIMIT 1");
        $query->execute([$this->bot->botName, $chat, $from, $until, $from, $until,
            ...$excluded, ...self::EXCLUDED_TYPES, ...$excluded]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** PDO MySQL normally buffers the entire result even with fetch(). */
    private function rows(int $chat, string $from, string $until): \Generator
    {
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($mysql) {
            $buffered = $this->db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
            $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        try {
            $query = $this->db->prepare("SELECT m.date, m.user_id, m.type, m.reply_to_message_id, m.message_id,
                    CASE WHEN m.type IN ('animation','sticker','text','rich_message')
                         THEN m.message END, p.user_id, p.type, p.date
                FROM {$this->table} m LEFT JOIN {$this->table} p
                  ON p.bot_name=m.bot_name AND p.chat_id=m.chat_id AND p.message_id=m.reply_to_message_id
                  AND p.message_id>0 AND p.message_id<m.message_id AND p.date>=? AND p.date<=m.date
                WHERE m.bot_name=? AND m.chat_id=? AND m.date>=? AND m.date<? ORDER BY m.date, m.message_id");
            $query->execute([$from, $this->bot->botName, $chat, $from, $until]);
            while ($row = $query->fetch(PDO::FETCH_NUM)) {
                yield $row;
            }
        } finally {
            if (isset($query)) { $query->closeCursor(); }
            if ($mysql) { $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered); }
        }
    }
}
