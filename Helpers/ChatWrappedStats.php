<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use kirde\KobametalBot\{Bot, Stats};
use PDO;

/** Annual archive statistics. Never fetch message bodies, raw updates or names. */
final class ChatWrappedStats
{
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

    public function report(int $chat, int $year, DateTimeZone $storage, DateTimeZone $local): ?array
    {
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
        $total = $replies = $burst = $peak = 0;
        $lastMinute = $peakMinute = null;
        foreach ($this->rows($chat, $from, $until) as [$date, $sender, $type, $parent]) {
            $sender = (int)$sender;
            if ($sender <= 0 || $sender === $this->selfId || Stats::isSystemUserId($sender)
                || !$type || in_array($type, Bot::SERVICE_EVENT_TYPES, true)
                || in_array($type, ['bot_command', 'community_chat_joined'], true)) {
                continue;
            }

            $minute = substr($date, 0, 16);
            if ($minute !== $lastMinute) {
                $lastMinute = $minute;
                $instant = (new DateTimeImmutable($minute, $storage))->setTimezone($local);
                $day = $instant->format('Y-m-d');
                $month = (int)$instant->format('n');
                $hour = (int)$instant->format('G');
                $burst = 0;
                $speakers = [];
            }
            $speakers[$sender] = true;
            if (++$burst > $peak) {
                $peak = $burst;
                $peakMinute = $instant->format('d.m H:i');
                $peakAuthors = count($speakers);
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
        }
        if (!$total) { return null; }

        $run = $streak = 0;
        for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
            $run = isset($days[$date->format('Y-m-d')]) ? $run + 1 : 0;
            $streak = max($streak, $run);
        }
        $bestDay = array_search(max($days), $days, true);
        return [
            'year'=>$year, 'timezone'=>$local->getName(), 'messages'=>$total,
            'authors'=>count($authors), 'days'=>count($days), 'streak'=>$streak,
            'months'=>$months, 'hours'=>$hours, 'formats'=>$formats, 'replies'=>$replies,
            'peak_hour'=>array_search(max($hours), $hours, true),
            'night'=>array_sum(array_slice($hours, 0, 6)),
            'peak_day'=>$bestDay, 'peak_day_count'=>$days[$bestDay],
            'peak_minute'=>$peakMinute, 'peak_minute_count'=>$peak, 'peak_minute_authors'=>$peakAuthors,
        ];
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
            $query = $this->db->prepare("SELECT date, user_id, type, reply_to_message_id FROM {$this->table}
                WHERE bot_name=? AND chat_id=? AND date>=? AND date<? ORDER BY date");
            $query->execute([$this->bot->botName, $chat, $from, $until]);
            while ($row = $query->fetch(PDO::FETCH_NUM)) {
                yield $row;
            }
        } finally {
            if (isset($query)) { $query->closeCursor(); }
            if ($mysql) { $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered); }
        }
    }
}
