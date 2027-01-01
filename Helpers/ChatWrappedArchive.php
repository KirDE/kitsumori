<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use kirde\KobametalBot\{Bot, Stats};
use PDO;

/** One immutable read scope. Projection modes keep unrelated bodies out of private summaries. */
final class ChatWrappedArchive
{
    private const EXCLUDED_TYPES = [...Bot::SERVICE_EVENT_TYPES, 'bot_command', 'community_chat_joined', '', '0'];
    public readonly string $table;

    public function __construct(private PDO $db, private string $prefix, private string $name,
        public readonly int $selfId, private array $otherBots = [])
    {
        if (!preg_match('/^[a-zA-Z0-9_]*$/D', $prefix) || $name === '') {
            throw new \InvalidArgumentException('Invalid archive scope');
        }
        $this->table = "`{$prefix}bot_messages`";
    }

    public static function bounds(int $chat, int $year, DateTimeZone $storage, DateTimeZone $local): array
    {
        if ($chat >= 0 || $year < 1000 || $year > 9998) {
            throw new \InvalidArgumentException('Invalid group or year');
        }
        $start = new DateTimeImmutable("$year-01-01 00:00:00", $local);
        return [$start->setTimezone($storage)->format('Y-m-d H:i:s'),
            $start->modify('+1 year')->setTimezone($storage)->format('Y-m-d H:i:s')];
    }

    /** Negative archive IDs are candidates only. Delivery verifies type and current membership. */
    public function candidates(int $year): array
    {
        // Allow for different calendar boundaries in the storage and chat zones.
        $query = $this->db->prepare("SELECT DISTINCT chat_id FROM {$this->table}
            WHERE bot_name=? AND chat_id<0 AND date>=? AND date<? ORDER BY chat_id");
        $query->execute([$this->name, ($year - 1).'-12-30', ($year + 1).'-01-03']);
        return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    }

    public function eligible(int $user, ?string $type): bool
    {
        return $user > 0 && $user !== $this->selfId && !isset($this->otherBots[$user]) && !Stats::isSystemUserId($user)
            && $type !== null && !in_array($type, self::EXCLUDED_TYPES, true);
    }

    // Bind both partitions explicitly: mixed legacy collations can otherwise prevent indexed message lookups.
    /** A recorded assistant reply has a confirmed Telegram ID. Read no dialogue content. */
    public function answers(int $chat, string $from, string $until): \Generator
    {
        $table = $this->prefix.'bot_ai_dialogs';
        $columns = $this->columns('bot_ai_dialogs');
        if (!$columns) { return; }
        $conversation = in_array('conversation_id',$columns,true) ? 'a.conversation_id' : 'NULL';
        $sql = "SELECT DISTINCT a.message_id, m.message_id, m.user_id, m.type, {$conversation}
            FROM `{$table}` a JOIN {$this->table} m
              ON m.bot_name=? AND m.chat_id=?
              AND m.bot_name=a.bot_name AND m.chat_id=a.chat_id AND m.message_id=a.reply_to_message_id
            WHERE a.bot_name=? AND a.chat_id=? AND a.role='assistant' AND a.created_at>=? AND a.created_at<?
              AND m.date>=? AND m.date<=a.created_at AND m.message_id>0 AND a.message_id>m.message_id
            ORDER BY a.message_id";
        foreach ($this->stream($sql,[$this->name,$chat,$this->name,$chat,$from,$until,$from]) as [$reply,$source,$author,$type,$thread]) {
            if ($this->eligible((int)$author,$type === 'bot_command' ? 'text' : $type)) {
                yield (int)$reply => [(int)$source,(int)$author,(int)$thread];
            }
        }
    }

    /** Only Telegram-confirmed outgoing photos are recorded here. Do not select filenames or paths. */
    public function pictures(int $chat,string $from,string $until): array
    {
        if (!$this->columns('bot_outgoing_original_media')) { return []; }
        $sql = "SELECT source_kind,COUNT(*),MIN(message_id) FROM `{$this->prefix}bot_outgoing_original_media`
            WHERE bot_name=? AND chat_id=? AND created_at>=? AND created_at<? AND message_id>0
            GROUP BY source_kind ORDER BY COUNT(*) DESC,source_kind";
        $pictures = [];
        foreach ($this->stream($sql,[$this->name,$chat,$from,$until]) as [$kind,$n,$source]) {
            if (in_array($kind,['ai_generated','ai_edited','meme','instagram'],true)) {
                $pictures[$kind] = ['count'=>(int)$n,'source'=>(int)$source];
            }
        }
        return $pictures;
    }

    /** Some older partitions predate the optional statistics columns. */
    private function columns(string $suffix): array
    {
        $table = $this->prefix.$suffix;
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return $this->db->query("PRAGMA table_info(`{$table}`)")->fetchAll(PDO::FETCH_COLUMN,1);
        }
        $query = $this->db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $query->execute([$table]);
        return $query->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Active state only. A single actor can leave several different reactions on one post. */
    public function reactions(int $chat, string $from, string $until, ?int $user = null, ?\Closure $onPost = null): array
    {
        $table = $this->prefix.'bot_message_reactions';
        $columns = $this->columns('bot_message_reactions');
        $typed = in_array('reaction_key',$columns,true);
        $empty = ['count'=>null,'given'=>null,'leader'=>null,'total'=>null,'sent'=>null,'actors'=>null,
            'first'=>null,'last'=>null,'kinds'=>[],'samples'=>[],'awards'=>[],'source'=>null,'sent_source'=>null];
        if (!$columns) { return $empty; }
        $key = $typed ? 'r.reaction_key' : 'NULL';
        $types = implode(',',array_fill(0,count(self::EXCLUDED_TYPES),'?'));
        $excluded = [$this->selfId,Stats::TELEGRAM_SYSTEM_USER_ID,...array_keys($this->otherBots)];
        $skip = implode(',',array_fill(0,count($excluded),'?'));
        $sql = "SELECT m.message_id, m.user_id, m.date, r.actor_id, {$key}, MIN(r.created_at), MAX(r.created_at)
            FROM `{$table}` r JOIN {$this->table} m
              ON m.bot_name=? AND m.chat_id=?
              AND m.bot_name=r.bot_name AND m.chat_id=r.chat_id AND m.message_id=r.message_id
            WHERE r.bot_name=? AND r.chat_id=? AND r.created_at>=? AND r.created_at<?
              AND m.date>=? AND m.date<? AND r.actor_type='user' AND r.actor_id>0
              AND m.message_id>0 AND m.user_id>0 AND m.user_id NOT IN ({$skip}) AND m.type NOT IN ({$types})
              AND r.actor_id<>m.user_id AND r.actor_id NOT IN ({$skip})
            GROUP BY m.message_id,m.user_id,m.date,r.actor_id".($typed ? ',r.reaction_key' : '')."
            ORDER BY m.message_id,r.actor_id";
        $params = [$this->name,$chat,$this->name,$chat,$from,$until,$from,$until,...$excluded,...self::EXCLUDED_TYPES,...$excluded];
        $leader = $post = $first = $last = $source = null;
        $count = $given = $total = $sent = 0;
        $actors = $kinds = $points = $awards = $samples = [];
        $finish = static function () use (&$post,&$leader,$onPost,$user): void {
            if (!$post || ($user !== null && $post['user_id'] !== $user)) { return; }
            if ($onPost && $post['n'] >= 2) { $onPost($post); }
            if (!$leader || $post['n'] > $leader['n']) { $leader = $post; }
        };
        foreach ($this->stream($sql,$params) as [$id,$author,$date,$actor,$reaction,$start,$end]) {
            $id = (int)$id;
            $author = (int)$author;
            $actor = (int)$actor;
            if ($user !== null && $user !== $author && $actor !== $user) { continue; }
            if ($actor === $user) {
                if (!isset($sentFirst) || $start < $sentFirst) { $sentFirst = $start; $sentSource = $id; }
                $sentLast = max($sentLast ?? null,$end);
            } else {
                if ($first === null || $start < $first) { $first = $start; $source = $id; }
                $last = max($last,$end);
            }
            if (($post['message_id'] ?? null) !== $id) {
                $finish();
                $post = ['message_id'=>$id,'user_id'=>$author,'posted'=>$date,'n'=>0,'total'=>0];
                $previous = null;
            }
            $vote = $previous !== $actor;
            $previous = $actor;
            if ($vote) { ++$post['n']; }
            ++$post['total'];
            if ($actor === $user) {
                if ($vote) { ++$given; }
                ++$sent;
                continue;
            }
            if ($vote) { ++$count; }
            $actors[$actor] = true;
            if (!$typed) { continue; }
            ++$total;
            // Do not surface arbitrary keys or custom emoji IDs in reports.
            $kind = match (true) {
                str_starts_with((string)$reaction,'custom_emoji:') => 'custom',
                $reaction === 'paid:paid' => 'paid',
                preg_match('/^emoji:(\X)$/uD',(string)$reaction,$m) && preg_match('/\p{Extended_Pictographic}/u',$m[1]) => $m[1],
                default => 'other',
            };
            $samples[$kind] ??= $id;
            $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
            if ($user === null) {
                foreach (['ovation'=>$author,'cheer'=>$actor] as $role=>$person) {
                    $points[$role][$person] ??= ['n'=>0,'start'=>$id];
                    ++$points[$role][$person]['n'];
                    $points[$role][$person]['end'] = $id;
                }
            }
        }
        $finish();
        if (!$first && !$sent) { return $empty; }
        foreach ($points as $role=>$scores) {
            $max = max(array_column($scores,'n'));
            $winners = array_filter($scores,static fn($s) => $s['n'] === $max);
            if ($max < 3 || count($winners) !== 1) { continue; }
            $winner = reset($winners);
            $awards[$role] = ['section'=>'awards','value'=>$max,'people'=>[array_key_first($winners)],
                'sources'=>array_values(array_unique([$winner['start'],$winner['end']]))];
        }
        arsort($kinds);
        $kinds = array_slice($kinds,0,5,true);
        return ['count'=>$count ?: null,'given'=>$given ?: null,'leader'=>$leader,'actors'=>count($actors) ?: null,
            'total'=>$total ?: null,'sent'=>$typed && $sent ? $sent : null,'kinds'=>$kinds,
            'samples'=>array_intersect_key($samples,$kinds),'sent_source'=>$sentSource ?? null,
            'first'=>$first ?? $sentFirst,'last'=>$last ?? $sentLast,'source'=>$source ?? $sentSource,'awards'=>$awards];
    }

    // The edit clock is supplied by Telegram; the original uses the DB insertion clock.
    // Restrict both to the observed year, without assuming that those clocks are ordered.
    public function edits(int $chat, string $from, string $until, ?int $user = null): ?array
    {
        if (!$this->columns('bot_message_edits')) { return null; }
        $table = $this->prefix.'bot_message_edits';
        $sql = "SELECT m.user_id,m.type,m.message_id,e.edit_date FROM `{$table}` e JOIN {$this->table} m
            ON m.bot_name=? AND m.chat_id=?
              AND m.bot_name=e.bot_name AND m.chat_id=e.chat_id AND m.message_id=e.message_id
            WHERE e.bot_name=? AND e.chat_id=? AND e.edit_date>=? AND e.edit_date<?
              AND m.date>=? AND m.date<? AND m.message_id>0".
            ($user === null ? '' : ' AND m.user_id=?').' ORDER BY e.edit_date,m.message_id';
        $params = [$this->name,$chat,$this->name,$chat,$from,$until,$from,$until];
        if ($user !== null) { $params[] = $user; }
        $posts = [];
        $count = 0;
        foreach ($this->stream($sql,$params) as [$author,$type,$id,$date]) {
            if (!$this->eligible((int)$author,$type)) { continue; }
            $first ??= $date;
            $last = $date;
            ++$count;
            $posts[$id] = true;
        }
        return $count ? compact('first','last','count') + ['posts'=>count($posts),'source'=>array_key_first($posts)] : null;
    }

    /** Require observed calendar boundaries and every month in both windows. No extrapolation. */
    public function comparison(int $chat,int $year,DateTimeZone $storage,DateTimeZone $local,
        string $first,string $last,array $months,?int $user=null): ?array
    {
        if ($year <= 1000 || $first !== "$year-01-01" || $last !== "$year-12-31"
            || count(array_filter($months)) !== 12) { return null; }
        [$from,$until] = self::bounds($chat,$year-1,$storage,$local);
        $sql = "SELECT date,user_id,type,message_id FROM {$this->table}
            WHERE bot_name=? AND chat_id=? AND date>=? AND date<? ORDER BY date,message_id";
        $previous = [];
        $start = $source = null;
        foreach ($this->stream($sql,[$this->name,$chat,$from,$until]) as [$date,$author,$type,$id]) {
            if (!$this->eligible((int)$author,$type)) { continue; }
            $when = (new DateTimeImmutable($date,$storage))->setTimezone($local);
            $start ??= $when->format('m-d');
            $end = $when->format('m-d');
            if ($user !== null && $user !== (int)$author) { continue; }
            $month = $when->format('m');
            $previous[$month] = ($previous[$month] ?? 0)+1;
            $source ??= (int)$id;
        }
        if ($start !== '01-01' || $end !== '12-31' || count($previous) !== 12) { return null; }
        return ['previous'=>array_sum($previous),'current'=>array_sum($months),
            'change'=>array_sum($months)-array_sum($previous),'source'=>$source];
    }

    /** Only re-read shortlisted text for local images. Later edits can withdraw wording from an earlier year. */
    public function previewSources(int $chat, string $from, string $until, array $ids): array
    {
        if (!$ids) { return []; }
        $ids = array_values(array_unique($ids));
        $marks = implode(',',array_fill(0,count($ids),'?'));
        $columns = $this->columns('bot_message_edits');
        $args = [$this->name,$chat,$from,$until,...$ids];
        $where = " WHERE m.bot_name=? AND m.chat_id=? AND m.date>=? AND m.date<?
            AND m.message_id IN ({$marks}) AND m.type IN ('text','rich_message')";
        if (!array_diff(['id','edit_date','edited_message'],$columns)) {
            $select = MessageArchive::select($this->prefix);
            array_unshift($args,$this->name);
        } else {
            $body = 'm.message';
            if ($columns) {
                // A metadata-only archive can identify an edit but cannot verify the current words.
                $body = "CASE WHEN EXISTS (SELECT 1 FROM `{$this->prefix}bot_message_edits` e
                    WHERE e.bot_name=? AND e.chat_id=m.chat_id AND e.message_id=m.message_id)
                    THEN '' ELSE m.message END";
                array_unshift($args,$this->name);
            }
            $select = "SELECT m.message_id,m.user_id,m.type,{$body} AS message FROM {$this->table} m";
        }
        $sources = [];
        foreach ($this->stream($select.$where,$args,PDO::FETCH_ASSOC) as $row) {
            if ($this->eligible((int)$row['user_id'],$row['type'])) {
                $sources[$row['message_id']] = StringsHelper::getPlainMessageText((string)$row['message'],$row['type']);
            }
        }
        return $sources;
    }

    /** Null selects the group projection, zero selects the owner counters, a positive ID selects own words. */
    public function rows(int $chat, string $from, string $until, ?int $personal = null): \Generator
    {
        $body = match (true) {
            $personal === 0 => "CASE WHEN m.type='bot_command' THEN m.message END",
            $personal !== null => "CASE WHEN m.user_id=? AND m.type IN ('text','rich_message','emoji','voice') THEN m.message END",
            default => "CASE WHEN m.type IN ('animation','sticker','text','rich_message','bot_command','emoji','voice') THEN m.message END",
        };
        $sql = "SELECT m.date, m.user_id, m.type, m.reply_to_message_id, m.message_id,
                    {$body}, p.user_id, p.type, p.date
                FROM {$this->table} m LEFT JOIN {$this->table} p
                  ON p.bot_name=m.bot_name AND p.chat_id=m.chat_id AND p.message_id=m.reply_to_message_id
                  AND p.message_id>0 AND p.message_id<m.message_id AND p.date>=? AND p.date<=m.date
                WHERE m.bot_name=? AND m.chat_id=? AND m.date>=? AND m.date<? ORDER BY m.date, m.message_id";
        $args = [$from, $this->name, $chat, $from, $until];
        if ($personal) { array_unshift($args,$personal); }
        yield from $this->stream($sql,$args);
    }

    /** Restore buffering also on early exit. No other queries run while a cursor is open. */
    private function stream(string $sql, array $args, int $mode = PDO::FETCH_NUM): \Generator
    {
        $mysql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($mysql) {
            $buffered = $this->db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
            $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        try {
            $query = $this->db->prepare($sql);
            $query->execute($args);
            while ($row = $query->fetch($mode)) {
                yield $row;
            }
        } finally {
            if (isset($query)) { $query->closeCursor(); }
            if ($mysql) { $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered); }
        }
    }
}
