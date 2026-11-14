<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use RuntimeException;

final class SocialContextRetriever
{
    private const MAX_TERMS = 4;
    private const MAX_TOPIC_EPISODES = 4;
    private const MAX_TOPIC_CANDIDATES = 32;
    private const MAX_EARLIEST_SCAN = 200;
    private const MAX_EARLIEST_EVIDENCE = 12;
    private const MAX_PER_TERM_CANDIDATES = 32;
    private const MAX_ENTITY_LINKS = 4;
    private const MAX_ENTITY_ACTIVITY_DAYS = 7;
    private const MAX_PAIR_EXCHANGES = 4;
    private const MAX_AUTHOR_EXAMPLES = 4;
    private const MAX_CLAIM_CANDIDATES = 144;
    private const MAX_CLAIM_CANDIDATES_PER_AUTHOR = 12;
    private const MAX_CLAIM_POOL_PER_ORDER = 600;

    private const STOP_WORDS = [
        'а', 'без', 'бы', 'был', 'была', 'были', 'было', 'быть', 'в', 'вам', 'вас', 'весь',
        'во', 'вот', 'все', 'всего', 'вы', 'где', 'да', 'даже', 'для', 'до', 'его', 'ее',
        'если', 'есть', 'еще', 'же', 'за', 'зачем', 'здесь', 'и', 'из', 'или', 'им', 'их',
        'как', 'какая', 'какой', 'когда', 'кто', 'ли', 'мне', 'может', 'мы', 'на', 'над',
        'надо', 'наш', 'не', 'него', 'нее', 'нет', 'но', 'ну', 'о', 'об', 'он', 'она', 'они',
        'от', 'по', 'под', 'при', 'про', 'с', 'со', 'так', 'такая', 'такое', 'такой', 'там',
        'вчера', 'завтра', 'сегодня', 'сколько', 'тебе', 'тебя', 'то', 'тоже', 'тот', 'ты', 'у', 'уже', 'что', 'чего', 'чем', 'эта',
        'эти', 'это', 'этот', 'я', 'the', 'this', 'that', 'what', 'who', 'with', 'from',
        'have', 'has', 'was', 'were', 'are', 'and', 'but', 'for', 'not', 'you', 'your',
    ];

    private string $table;
    private string $usersTable;

    public function __construct(private object $db, string $prefix, private string $botName, private array $mentionStopWords=[])
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new RuntimeException('Invalid database prefix.');
        }
        $this->table = '`' . $prefix . 'bot_messages`';
        $this->usersTable = '`' . $prefix . 'bot_users`';
    }

    /** @return list<string> */
    public static function extractTerms(string $text, array $mentionStopWords=[]): array
    {
        $text = preg_replace('~https?://\S+|@[\p{L}\p{N}_]+~u', ' ', $text);
        $tokens = preg_split('/[^\p{L}\p{N}_-]+/u', (string)$text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $emphasized = [];
        $ordinary = [];
        foreach ($tokens as $token) {
            $token = trim($token, "_- ");
            $normalized = mb_strtolower($token);
            if (mb_strlen($normalized) < 4 || in_array($normalized, array_merge(self::STOP_WORDS,$mentionStopWords), true) || preg_match('/^\d+$/', $normalized)) {
                continue;
            }
            if (preg_match('/^\p{Lu}/u', $token)) {
                $emphasized[$normalized] = true;
            } else {
                $ordinary[$normalized] = true;
            }
        }

        return array_slice(array_keys($emphasized + $ordinary), 0, self::MAX_TERMS);
    }

    /** @param list<string> $terms */
    public static function buildBooleanSearch(array $terms): string
    {
        return implode(' ', array_map(static function (string $term): string {
            // MariaDB FULLTEXT has no Russian morphology. A conservative noun/
            // adjective ending trim lets «акула» find «акулу» and «акулой».
            if (preg_match('/[а-яё]/u', $term) && mb_strlen($term) >= 5) {
                foreach (['иями', 'ями', 'ами', 'ого', 'ему', 'ому', 'ыми', 'ими', 'ой', 'ей', 'ам', 'ям', 'ах', 'ях', 'ов', 'ев', 'а', 'я', 'ы', 'и', 'у', 'ю', 'е', 'о', 'ь'] as $suffix) {
                    if (str_ends_with($term, $suffix) && mb_strlen($term) - mb_strlen($suffix) >= 4) {
                        $term = mb_substr($term, 0, -mb_strlen($suffix));
                        break;
                    }
                }
            }
            return $term . '*';
        }, $terms));
    }

    /**
     * @return array{terms:list<string>, topic_episodes:list<array<string,mixed>>,
     *               entity_links:list<array<string,mixed>>, named_participants:list<array<string,mixed>>,
     *               entity_activity:list<array<string,mixed>>, entity_activity_summary:?array<string,mixed>,
     *               pair_exchanges:list<array<string,mixed>>, reply_author_examples:list<array<string,mixed>>}
     */
    public function retrieve(
        int|string $chatId,
        int $beforeMessageId,
        string $text,
        int|string|null $currentUserId,
        int|string|null $replyUserId
    ): array {
        $terms = self::extractTerms($text,$this->mentionStopWords);
        $earliestBotMentions = $this->findEarliestBotMentions($chatId, $beforeMessageId, $text);
        $emphasizedTerms = $this->extractEmphasizedTerms($text, $terms);
        $namedParticipants = $this->resolveNamedParticipants($emphasizedTerms, $chatId, $beforeMessageId);
        $topicEvidence = $terms === [] ? ['episodes' => [], 'entity_links' => []] : $this->findTopicEvidence(
            $chatId,
            $beforeMessageId,
            $terms,
            $text
        );
        $pairExchanges = $currentUserId !== null && $replyUserId !== null &&
            (string)$currentUserId !== (string)$replyUserId
            ? $this->findPairExchanges($chatId, $beforeMessageId, $currentUserId, $replyUserId)
            : [];
        $replyAuthorExamples = $replyUserId !== null
            ? $this->findReplyAuthorExamples($chatId, $beforeMessageId, $replyUserId)
            : [];
        $entityActivity = $this->findEntityActivity(
            $chatId,
            $beforeMessageId,
            $text,
            $namedParticipants
        );

        return [
            'terms' => $terms,
            'duration_counters' => $this->findDurationCounters($chatId, $beforeMessageId, $text),
            'earliest_bot_mentions' => $earliestBotMentions,
            'topic_episodes' => $topicEvidence['episodes'],
            'entity_links' => $topicEvidence['entity_links'],
            'named_participants' => $namedParticipants,
            'entity_activity' => $entityActivity,
            'entity_activity_summary' => $this->summarizeConsecutiveActivity($entityActivity),
            'pair_exchanges' => $pairExchanges,
            'reply_author_examples' => $replyAuthorExamples,
        ];
    }

    /**
     * Author-scoped day counters must not compete with global FULLTEXT ranking.
     * Return source evidence, not a claim that the reported state continued.
     * @return list<array<string,mixed>>
     */
    private function findDurationCounters(int|string $chatId, int $beforeMessageId, string $text): array
    {
        // Use only the current question, not unrelated appended reply/dialog text.
        $question = explode("\n", $text, 2)[0];
        if (preg_match('/(?<!\p{L})(?:сколько\s+дн(?:ей|я)|какой\s+день)(?!\p{L})/iu', $question) !== 1) {
            return [];
        }
        $handles = $this->extractMentionHandles($question);
        if (count($handles) !== 1) {
            return [];
        }
        $users = $this->resolveMentionedUsers([['message' => '@' . $handles[0]]]);
        $user = $users[mb_strtolower($handles[0])] ?? null;
        if ($user === null) {
            return [];
        }
        $terms = array_values(array_filter(self::extractTerms($question,$this->mentionStopWords), static fn(string $term): bool =>
            !preg_match('/^(?:день|дней|дня|дни|какой|груст|грущ|скуч|жд[её]|ждать)/u', $term)
        ));
        if ($terms === []) {
            return [];
        }
        $search = self::buildBooleanSearch($terms);
        $statement = $this->db->query(
            "SELECT message_id, user_id, type, message, date FROM {$this->table}
             WHERE bot_name = :bot_name AND chat_id = :chat_id
               AND message_id < :before_message_id AND user_id = :duration_user_id
               AND MATCH(message) AGAINST (:duration_search IN BOOLEAN MODE)
             ORDER BY message_id DESC LIMIT 160",
            [':bot_name' => $this->botName, ':chat_id' => (string)$chatId,
                ':before_message_id' => $beforeMessageId, ':duration_user_id' => (string)$user['user_id'],
                ':duration_search' => $search]
        );
        $rows = is_object($statement) && method_exists($statement, 'fetchAll')
            ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [];
        $counters = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $body = StringsHelper::getPlainMessageText((string)($row['message'] ?? ''), $row['type'] ?? null);
            if (preg_match('/(?<!\p{L})день\s*[:№#-]?\s*(\d{1,5})(?![\p{L}\p{N}])/iu', $body, $match) !== 1) {
                continue;
            }
            $days = (int)$match[1];
            if ($days < 1) {
                continue;
            }
            $counters[] = array_merge($row, ['counter_days' => $days, 'handle' => $handles[0], 'plain_text' => $body]);
            if (count($counters) >= 4) {
                break;
            }
        }
        return $counters;
    }

    /**
     * Chronological candidates for explicit "first time @user was called a bot" questions.
     * FULLTEXT relevance/recency windows cannot establish an earliest occurrence; the
     * short word «бот» is not reliably indexed. Replies can say only «ты бот».
     * A candidate is not itself proof that it describes the named participant.
     *
     * @return ?array{handle:string,user_id:int|string,aliases:list<string>,candidates:list<array<string,mixed>>,complete:bool,list_capped:bool}
     */
    private function findEarliestBotMentions(int|string $chatId, int $beforeMessageId, string $text): ?array
    {
        if (preg_match('/(?<!\p{L})(?:перв(?:ое|ый|ая|ую|ым)|впервые|сам(?:ое|ый|ая)\s+ранн)(?!\p{L})/iu', $text) !== 1 ||
            preg_match('/(?<!\p{L})бот(?:а|ом|ы|у|е)?(?!\p{L})/iu', $text) !== 1 ||
            preg_match('/@([A-Za-z0-9_]{5,32})/', $text, $match) !== 1) {
            return null;
        }

        $handle = $match[1];
        $users = $this->resolveMentionedUsers([['message' => '@' . $handle]]);
        $user = $users[mb_strtolower($handle)] ?? null;
        if ($user === null) {
            return null;
        }

        // A participant can be named without an @mention or Telegram reply.
        // Only the resolved participant's profile supplies possible aliases.
        $profileStatement = $this->db->query(
            "SELECT user_first_name, user_last_name FROM {$this->usersTable}
             WHERE bot_name = :bot_name AND user_id = :target_user_id LIMIT 1",
            [':bot_name' => $this->botName, ':target_user_id' => (string)$user['user_id']]
        );
        $profileRows = is_object($profileStatement) && method_exists($profileStatement, 'fetchAll')
            ? $profileStatement->fetchAll(\PDO::FETCH_ASSOC)
            : [];
        $profile = $profileRows[0] ?? [];
        $aliases = self::profileNameVariants(
            (string)($profile['user_first_name'] ?? ''),
            (string)($profile['user_last_name'] ?? '')
        );

        $base = "SELECT m.message_id, m.user_id, m.reply_to_message_id, m.type, m.message, m.date,
                    p.message_id AS parent_message_id, p.user_id AS parent_user_id,
                    p.type AS parent_type, p.message AS parent_message, p.date AS parent_date
                 FROM {$this->table} m
                 LEFT JOIN {$this->table} p ON p.bot_name = m.bot_name
                    AND p.chat_id = m.chat_id AND p.message_id = m.reply_to_message_id
                 WHERE m.bot_name = :bot_name AND m.chat_id = :chat_id
                    AND m.message_id < :before_message_id
                    AND m.type IN ('text', 'bot_command', 'rich_message')
                    AND m.message LIKE :bot_word";
        $params = [
            ':bot_name' => $this->botName,
            ':chat_id' => (string)$chatId,
            ':before_message_id' => $beforeMessageId,
            ':bot_word' => '%бот%',
        ];
        $queries = [
            [$base . ' AND MATCH(m.message) AGAINST (:handle IN BOOLEAN MODE)'
                . ' ORDER BY m.message_id ASC LIMIT ' . (self::MAX_EARLIEST_SCAN + 1),
                $params + [':handle' => mb_strtolower($handle) . '*']],
            [$base . ' AND p.user_id = :target_user_id'
                . ' ORDER BY m.message_id ASC LIMIT ' . (self::MAX_EARLIEST_SCAN + 1),
                $params + [':target_user_id' => (string)$user['user_id']]],
        ];
        foreach ($aliases as $alias) {
            $queries[] = [
                $base . ' AND MATCH(m.message) AGAINST (:profile_alias IN BOOLEAN MODE)'
                    . ' ORDER BY m.message_id ASC LIMIT ' . (self::MAX_EARLIEST_SCAN + 1),
                $params + [':profile_alias' => self::buildBooleanSearch([$alias])],
            ];
        }

        $candidates = [];
        $complete = true;
        foreach ($queries as [$sql, $bindings]) {
            $statement = $this->db->query($sql, $bindings);
            $rows = is_object($statement) && method_exists($statement, 'fetchAll')
                ? $statement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            if (count($rows) > self::MAX_EARLIEST_SCAN) {
                $complete = false;
            }
            foreach (array_slice($rows, 0, self::MAX_EARLIEST_SCAN) as $row) {
                $message = (string)($row['message'] ?? '');
                if (preg_match('/(?<!\p{L})бот(?:а|ом|ы|у|е)?(?!\p{L})/iu', $message) !== 1) {
                    continue; // «саботирует» and JSON is_bot:false are not bot claims.
                }
                $isDirectMention = preg_match('/@' . preg_quote($handle, '/') . '(?![A-Za-z0-9_])/iu', $message) === 1;
                $isReply = (string)($row['parent_user_id'] ?? '') === (string)$user['user_id'];
                $matchedAlias = null;
                foreach ($aliases as $alias) {
                    if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($alias, '/') . '(?![\p{L}\p{N}])/iu', $message) === 1) {
                        $matchedAlias = $alias;
                        break;
                    }
                }
                if ($isDirectMention || $isReply || $matchedAlias !== null) {
                    $row['matched_profile_alias'] = $matchedAlias;
                    $key = (string)$row['message_id'];
                    if (!isset($candidates[$key]) || $matchedAlias !== null) {
                        $candidates[$key] = $row;
                    }
                }
            }
        }
        uasort($candidates, static fn(array $a, array $b): int => (int)$a['message_id'] <=> (int)$b['message_id']);

        // Proximity is source context, never proof of identity or intent.
        foreach (array_slice($candidates, 0, self::MAX_EARLIEST_EVIDENCE, true) as $key => $candidate) {
            if (empty($candidate['matched_profile_alias'])) {
                continue;
            }
            $statement = $this->db->query(
                "SELECT message_id, user_id, date FROM {$this->table}
                 WHERE bot_name = :bot_name AND chat_id = :chat_id
                   AND message_id < :candidate_id ORDER BY message_id DESC LIMIT 3",
                [':bot_name' => $this->botName, ':chat_id' => (string)$chatId,
                    ':candidate_id' => (int)$candidate['message_id']]
            );
            $neighbors = is_object($statement) && method_exists($statement, 'fetchAll')
                ? $statement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            foreach ($neighbors as $neighbor) {
                if ((string)($neighbor['user_id'] ?? '') !== (string)$user['user_id'] ||
                    abs(strtotime((string)($candidate['date'] ?? '')) - strtotime((string)($neighbor['date'] ?? ''))) > 300) {
                    continue;
                }
                $candidates[$key]['nearby_target_message_id'] = $neighbor['message_id'];
                break;
            }
        }

        return [
            'handle' => $handle,
            'user_id' => $user['user_id'],
            'aliases' => $aliases,
            'candidates' => array_slice(array_values($candidates), 0, self::MAX_EARLIEST_EVIDENCE),
            'complete' => $complete,
            'list_capped' => count($candidates) > self::MAX_EARLIEST_EVIDENCE,
        ];
    }

    /** @return list<string> */
    public static function profileNameVariants(string $firstName, string $lastName): array
    {
        preg_match_all('/[\p{L}]{4,}/u', mb_strtolower($firstName . ' ' . $lastName), $matches);
        $aliases = [];
        foreach (array_slice($matches[0] ?? [], 0, 4) as $name) {
            $aliases[$name] = true;
            if (preg_match('/^[a-z]+$/', $name) !== 1) {
                continue;
            }
            $cyrillic = strtr($name, [
                'shch' => 'щ', 'sch' => 'щ', 'zh' => 'ж', 'kh' => 'х', 'ch' => 'ч',
                'sh' => 'ш', 'ts' => 'ц', 'yu' => 'ю', 'ya' => 'я', 'yo' => 'ё',
                'a' => 'а', 'b' => 'б', 'c' => 'к', 'd' => 'д', 'e' => 'е', 'f' => 'ф',
                'g' => 'г', 'h' => 'х', 'i' => 'и', 'j' => 'дж', 'k' => 'к', 'l' => 'л',
                'm' => 'м', 'n' => 'н', 'o' => 'о', 'p' => 'п', 'q' => 'к', 'r' => 'р',
                's' => 'с', 't' => 'т', 'u' => 'у', 'v' => 'в', 'w' => 'в', 'x' => 'кс',
                'y' => 'ы', 'z' => 'з',
            ]);
            if (mb_strlen($cyrillic) >= 4) {
                $aliases[$cyrillic] = true;
                if (preg_match('/(?:ya|yu)$/', $name) === 1 &&
                    preg_match('/[бвгджзклмнпрстфхцчшщ][яю]$/u', $cyrillic) === 1) {
                    $aliases[mb_substr($cyrillic, 0, -1) . 'ь' . mb_substr($cyrillic, -1)] = true;
                }
            }
        }
        return array_slice(array_keys($aliases), 0, 8);
    }

    /**
     * Build a broad, diverse candidate pool for structured claim extraction.
     * These rows are evidence candidates only; callers must not treat message
     * authors as subjects of the relation until the claim extractor verifies
     * the statement, polarity and modality.
     *
     * @return list<array<string,mixed>>
     */
    public function retrieveClaimCandidates(
        int|string $chatId,
        int $beforeMessageId,
        string $text,
        ?array $plannedTerms = null
    ): array {
        $terms = $plannedTerms === null
            ? self::extractTerms($text,$this->mentionStopWords)
            : $this->normalizePlannedTerms($plannedTerms);
        if ($terms === []) {
            return [];
        }

        $search = self::buildBooleanSearch($terms);
        $sql = "SELECT
                    m.message_id, m.user_id, m.reply_to_message_id, m.type, m.message, m.date,
                    u.user_first_name, u.user_last_name, u.user_username,
                    p.message_id AS parent_message_id, p.user_id AS parent_user_id,
                    p.type AS parent_type, p.message AS parent_message, p.date AS parent_date,
                    pu.user_first_name AS parent_user_first_name,
                    pu.user_last_name AS parent_user_last_name,
                    pu.user_username AS parent_user_username,
                    MATCH(m.message) AGAINST (:search IN BOOLEAN MODE) AS relevance
                FROM {$this->table} m
                LEFT JOIN {$this->usersTable} u
                  ON u.bot_name = m.bot_name AND u.user_id = m.user_id
                LEFT JOIN {$this->table} p
                  ON p.bot_name = m.bot_name AND p.chat_id = m.chat_id
                 AND p.message_id = m.reply_to_message_id
                LEFT JOIN {$this->usersTable} pu
                  ON pu.bot_name = p.bot_name AND pu.user_id = p.user_id
                WHERE m.bot_name = :bot_name AND m.chat_id = :chat_id
                  AND m.message_id < :before_message_id
                  AND m.type IN ('text', 'bot_command', 'rich_message')
                  AND MATCH(m.message) AGAINST (:search_match IN BOOLEAN MODE)";
        $params = [
            ':search' => $search,
            ':search_match' => $search,
            ':bot_name' => $this->botName,
            ':chat_id' => (string)$chatId,
            ':before_message_id' => $beforeMessageId,
        ];

        $pool = [];
        foreach (['relevance DESC, m.date DESC', 'm.date DESC, relevance DESC'] as $order) {
            $statement = $this->db->query(
                $sql . " ORDER BY {$order} LIMIT " . self::MAX_CLAIM_POOL_PER_ORDER,
                $params
            );
            $rows = is_object($statement) && method_exists($statement, 'fetchAll')
                ? $statement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!empty($row['message_id'])) {
                    $pool[(string)$row['message_id']] = $row;
                }
            }
        }

        foreach ($terms as $term) {
            $termSearch = self::buildBooleanSearch([$term]);
            $termParams = $params;
            $termParams[':search'] = $termSearch;
            $termParams[':search_match'] = $termSearch;
            $statement = $this->db->query(
                $sql . ' ORDER BY m.date DESC, relevance DESC LIMIT ' . self::MAX_CLAIM_POOL_PER_ORDER,
                $termParams
            );
            $rows = is_object($statement) && method_exists($statement, 'fetchAll')
                ? $statement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!empty($row['message_id'])) {
                    $pool[(string)$row['message_id']] = $row;
                }
            }
        }

        $byAuthor = [];
        foreach ($pool as $row) {
            $author = (string)($row['user_id'] ?? 'unknown');
            $byAuthor[$author][] = $row;
        }

        $selectedByAuthor = [];
        foreach ($byAuthor as $author => $rows) {
            foreach ($rows as &$row) {
                $row['_claim_score'] = self::claimEvidenceScore($row);
            }
            unset($row);
            usort($rows, static fn(array $left, array $right): int =>
                ((float)($right['_claim_score'] ?? 0) <=> (float)($left['_claim_score'] ?? 0)) ?:
                ((int)($right['message_id'] ?? 0) <=> (int)($left['message_id'] ?? 0))
            );
            $selected = array_slice($rows, 0, 8);
            usort($rows, static fn(array $left, array $right): int =>
                (int)($left['message_id'] ?? 0) <=> (int)($right['message_id'] ?? 0)
            );
            $selected = array_merge($selected, array_slice($rows, 0, 2), array_slice($rows, -2));
            $selectedByAuthor[$author] = [];
            foreach ($selected as $row) {
                $selectedByAuthor[$author][(string)$row['message_id']] = $row;
            }
        }
        uasort($selectedByAuthor, static fn(array $left, array $right): int =>
            ((float)(reset($right)['_claim_score'] ?? 0) <=> (float)(reset($left)['_claim_score'] ?? 0))
        );
        $result = [];
        for ($round = 0; $round < self::MAX_CLAIM_CANDIDATES_PER_AUTHOR; $round++) {
            foreach ($selectedByAuthor as $rows) {
                $row = array_values($rows)[$round] ?? null;
                if ($row === null) {
                    continue;
                }
                unset($row['_claim_score']);
                $result[] = $row;
                if (count($result) >= self::MAX_CLAIM_CANDIDATES) {
                    return $result;
                }
            }
        }
        return $result;
    }

    /** @param list<mixed> $plannedTerms @return list<string> */
    private function normalizePlannedTerms(array $plannedTerms): array
    {
        $terms = [];
        $searches = [];
        foreach (array_slice($plannedTerms, 0, 8) as $term) {
            $tokens = preg_split('/[^\p{L}\p{N}_-]+/u', mb_strtolower(trim((string)$term)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($tokens as $token) {
                if (mb_strlen($token) >= 4 && !in_array($token, self::STOP_WORDS, true)) {
                    $search = self::buildBooleanSearch([$token]);
                    if (!isset($searches[$search])) {
                        $terms[$token] = true;
                        $searches[$search] = true;
                    }
                }
            }
        }
        return array_slice(array_keys($terms), 0, 8);
    }

    /** @param array<string,mixed> $row */
    private static function claimEvidenceScore(array $row): float
    {
        $text = mb_strtolower((string)($row['message'] ?? '') . "\n" . (string)($row['parent_message'] ?? ''));
        $score = min(10.0, max(0.0, (float)($row['relevance'] ?? 0)));
        if (preg_match('/(?:^|[^\p{L}])(я|мы|мне|меня|у меня|наш[аи]?)(?:[^\p{L}]|$)/u', $text) === 1) {
            $score += 25.0;
        }
        if (preg_match('/был|была|были|ездил|ездила|летал|летала|жил|жила|тусил|тусила|пребыва|остал|видел|видела/u', $text) === 1) {
            $score += 25.0;
        }
        if (preg_match('/\bне\b|если|план|собира|поед|полет|хотел|хотела|вроде/u', $text) === 1) {
            $score += 20.0;
        }
        if (!empty($row['parent_message_id'])) {
            $score += 5.0;
        }
        return $score;
    }

    /**
     * Retrieve both high-relevance and recent candidates, then rerank them by
     * social evidence. Raw FULLTEXT relevance alone rewards repeated words,
     * which can hide a much stronger reply such as "@akula_demo" -> "Акула".
     *
     * @param list<string> $terms
     * @return array{episodes:list<array<string,mixed>>,entity_links:list<array<string,mixed>>}
     */
    private function findTopicEvidence(int|string $chatId, int $beforeMessageId, array $terms, string $text): array
    {
        $search = self::buildBooleanSearch($terms);
        $baseSql = "SELECT
                    m.message_id, m.user_id, m.reply_to_message_id, m.type, m.message, m.date,
                    p.message_id AS parent_message_id, p.user_id AS parent_user_id,
                    p.type AS parent_type, p.message AS parent_message, p.date AS parent_date,
                    MATCH(m.message) AGAINST (:search IN BOOLEAN MODE) AS relevance
                FROM {$this->table} m
                LEFT JOIN {$this->table} p
                  ON p.bot_name = m.bot_name AND p.chat_id = m.chat_id
                 AND p.message_id = m.reply_to_message_id
                WHERE m.bot_name = :bot_name AND m.chat_id = :chat_id
                  AND m.message_id < :before_message_id
                  AND m.type IN ('text', 'bot_command', 'rich_message')
                  AND MATCH(m.message) AGAINST (:search_match IN BOOLEAN MODE)";

        $params = [
            ':search' => $search,
            ':search_match' => $search,
            ':bot_name' => $this->botName,
            ':chat_id' => (string)$chatId,
            ':before_message_id' => $beforeMessageId,
        ];

        $candidates = [];
        foreach (['relevance DESC, m.date DESC', 'm.date DESC, relevance DESC'] as $order) {
            $statement = $this->db->query(
                $baseSql . " ORDER BY {$order} LIMIT " . self::MAX_TOPIC_CANDIDATES,
                $params
            );
            $rows = is_object($statement) && method_exists($statement, 'fetchAll')
                ? $statement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!empty($row['message_id'])) {
                    $candidates[(string)$row['message_id']] = $row;
                }
            }
        }

        // A combined Boolean query treats unprefixed terms as alternatives.
        // Guarantee a small recent pool for every individual term so a common
        // intent word (for example «бухал») cannot crowd the named subject
        // («Игорь») out before reranking.
        foreach ($terms as $term) {
            $termSearch = self::buildBooleanSearch([$term]);
            $termParams = $params;
            $termParams[':search'] = $termSearch;
            $termParams[':search_match'] = $termSearch;
            $statement = $this->db->query(
                $baseSql . ' ORDER BY m.date DESC, relevance DESC LIMIT ' . self::MAX_PER_TERM_CANDIDATES,
                $termParams
            );
            $rows = is_object($statement) && method_exists($statement, 'fetchAll')
                ? $statement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (empty($row['message_id'])) {
                    continue;
                }
                $key = (string)$row['message_id'];
                if (!isset($candidates[$key]) ||
                    (float)($row['relevance'] ?? 0) > (float)($candidates[$key]['relevance'] ?? 0)) {
                    $candidates[$key] = $row;
                }
            }
        }

        $resolvedUsers = $this->resolveMentionedUsers($candidates);
        foreach ($candidates as &$candidate) {
            $candidate['_resolved_mentions'] = [];
            foreach ($this->extractMentionHandles(
                (string)($candidate['message'] ?? '') . "\n" . (string)($candidate['parent_message'] ?? '')
            ) as $handle) {
                $key = mb_strtolower($handle);
                if (!isset($resolvedUsers[$key])) {
                    continue;
                }
                $resolved = $resolvedUsers[$key];
                if (!$this->usernameMatchesTerms((string)$resolved['user_username'], $terms)) {
                    continue;
                }
                $candidate['_resolved_mentions'][$key] = $resolved;
            }
        }
        unset($candidate);

        $quantityIntent = preg_match('/\bсколько\b/ui', $text) === 1;
        $emphasizedTerms = $this->extractEmphasizedTerms($text, $terms);
        uasort($candidates, function (array $left, array $right) use ($terms, $quantityIntent, $emphasizedTerms, $text): int {
            $score = function (array $row) use ($terms, $quantityIntent, $emphasizedTerms, $text): float {
                $resolvedMention = !empty($row['_resolved_mentions']) ? 100.0 : 0.0;
                $replyEvidence = !empty($row['parent_message_id']) ? 15.0 : 0.0;
                $evidenceText = (string)($row['message'] ?? '') . "\n" . (string)($row['parent_message'] ?? '');
                $termCoverage = 12.0 * $this->countMatchingTerms($evidenceText, $terms);
                $emphasizedEntity = 35.0 * $this->countMatchingTerms($evidenceText, $emphasizedTerms);
                $hasNumber = preg_match('/(?<!\p{L})\d+(?:[.,]\d+)?/u', $evidenceText) === 1;
                $quantityEvidence = $quantityIntent && $hasNumber
                    ? 20.0
                    : 0.0;
                $intentEvidence = $this->scoreIntentEvidence($text, $evidenceText, $hasNumber);
                // Cap term-frequency influence: repetition is useful, but must
                // never outweigh a resolved participant mention.
                $fulltext = min(max((float)($row['relevance'] ?? 0), 0.0), 10.0);
                return $resolvedMention + $replyEvidence + $termCoverage + $emphasizedEntity +
                    $quantityEvidence + $intentEvidence + $fulltext;
            };
            $comparison = $score($right) <=> $score($left);
            return $comparison !== 0
                ? $comparison
                : ((int)($right['message_id'] ?? 0) <=> (int)($left['message_id'] ?? 0));
        });

        $episodes = [];
        $entityLinks = [];
        $perAuthor = [];
        foreach ($candidates as $candidate) {
            $authorKey = (string)($candidate['user_id'] ?? 'unknown');
            if (($perAuthor[$authorKey] ?? 0) >= 2) {
                continue;
            }
            foreach ($candidate['_resolved_mentions'] as $key => $resolved) {
                $linkKey = $key . ':' . (string)$resolved['user_id'];
                if (!isset($entityLinks[$linkKey]) && count($entityLinks) < self::MAX_ENTITY_LINKS) {
                    $entityLinks[$linkKey] = [
                        'username' => $resolved['user_username'],
                        'user_id' => $resolved['user_id'],
                        'message_id' => $candidate['message_id'],
                        'parent_message_id' => $candidate['parent_message_id'] ?? null,
                    ];
                }
            }
            unset($candidate['_resolved_mentions']);
            $episodes[] = $candidate;
            $perAuthor[$authorKey] = ($perAuthor[$authorKey] ?? 0) + 1;
            if (count($episodes) >= self::MAX_TOPIC_EPISODES) {
                break;
            }
        }

        return [
            'episodes' => $episodes,
            'entity_links' => array_values($entityLinks),
        ];
    }

    /** @param list<string> $terms @return list<string> */
    private function extractEmphasizedTerms(string $text, array $terms): array
    {
        preg_match_all('/(?<![\p{L}\p{N}_-])(\p{Lu}[\p{L}\p{N}_-]{3,})/u', $text, $matches);
        $allowed = array_fill_keys($terms, true);
        $result = [];
        foreach ($matches[1] ?? [] as $match) {
            $normalized = mb_strtolower(trim((string)$match, "_- "));
            if (isset($allowed[$normalized])) {
                $result[$normalized] = true;
            }
        }
        return array_keys($result);
    }

    /** @param list<string> $terms */
    private function countMatchingTerms(string $text, array $terms): int
    {
        $text = mb_strtolower($text);
        $matched = 0;
        foreach ($terms as $term) {
            $prefix = rtrim(self::buildBooleanSearch([$term]), '*');
            if ($prefix !== '' && mb_strpos($text, $prefix) !== false) {
                $matched++;
            }
        }
        return $matched;
    }

    private function scoreIntentEvidence(string $query, string $evidence, bool $hasNumber): float
    {
        $query = mb_strtolower($query);
        $evidence = mb_strtolower($evidence);

        if (preg_match('/бух|выпи|\bпил|напил|нажрал|набубен|алко/u', $query) !== 1) {
            return 0.0;
        }

        $score = preg_match('/бух|выпи|\bпил|нажрал|набубен|алкаш|пив/u', $evidence) === 1
            ? 30.0
            : 0.0;
        $asksDuration = preg_match('/дн(?:я|ей|ём|ем|и)?|сут(?:к|ок)|недел|месяц/u', $query) === 1;
        if ($asksDuration && $score > 0.0 && preg_match('/кажд[^\n]{0,20}дн/u', $evidence) === 1) {
            $score += 60.0;
        } elseif (!$asksDuration && $hasNumber && preg_match('/литр|\bмл\b|пив|бутыл|круж|бокал|бан(?:к|оч|ок|ки|ка)/u', $evidence) === 1) {
            $score += 50.0;
        }
        return $score;
    }

    /**
     * Resolve explicit capitalized names against registered Telegram profile
     * fields. The g/h variants cover common Igor/Ihor transliteration without
     * inventing a free-form nickname relationship.
     *
     * @param list<string> $terms
     * @return list<array<string,mixed>>
     */
    private function resolveNamedParticipants(array $terms, int|string $chatId, int $beforeMessageId): array
    {
        if ($terms === []) {
            return [];
        }
        $variants = [];
        foreach ($terms as $term) {
            $normalized = $this->normalizeEntityToken($term);
            foreach (array_unique([$term, $normalized, str_replace('g', 'h', $normalized), str_replace('h', 'g', $normalized)]) as $variant) {
                if (mb_strlen($variant) >= 4) {
                    $variants[mb_strtolower($variant)] = $term;
                }
            }
        }
        if ($variants === []) {
            return [];
        }

        $placeholderLists = ['first' => [], 'last' => [], 'username' => []];
        $params = [':bot_name' => $this->botName];
        foreach (array_keys($variants) as $index => $variant) {
            foreach (array_keys($placeholderLists) as $field) {
                $placeholder = ':' . $field . '_name_' . $index;
                $placeholderLists[$field][] = $placeholder;
                $params[$placeholder] = $variant;
            }
        }
        $statement = $this->db->query(
            "SELECT user_id, user_first_name, user_last_name, user_username
             FROM {$this->usersTable}
             WHERE bot_name = :bot_name AND (
                LOWER(COALESCE(user_first_name, '')) IN (" . implode(', ', $placeholderLists['first']) . ") OR
                LOWER(COALESCE(user_last_name, '')) IN (" . implode(', ', $placeholderLists['last']) . ") OR
                LOWER(COALESCE(user_username, '')) IN (" . implode(', ', $placeholderLists['username']) . ")
             )",
            $params
        );
        $rows = is_object($statement) && method_exists($statement, 'fetchAll')
            ? $statement->fetchAll(\PDO::FETCH_ASSOC)
            : [];
        $resolved = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!isset($row['user_id'])) {
                continue;
            }
            $profileValues = [
                mb_strtolower((string)($row['user_first_name'] ?? '')),
                mb_strtolower((string)($row['user_last_name'] ?? '')),
                mb_strtolower((string)($row['user_username'] ?? '')),
            ];
            $matchedTerm = null;
            foreach ($profileValues as $value) {
                $normalized = $this->normalizeEntityToken($value);
                foreach (array_unique([$value, $normalized, str_replace('g', 'h', $normalized), str_replace('h', 'g', $normalized)]) as $variant) {
                    if (isset($variants[$variant])) {
                        $matchedTerm = $variants[$variant];
                        break 2;
                    }
                }
            }
            if ($matchedTerm === null) {
                continue;
            }
            $activityStatement = $this->db->query(
                "SELECT MAX(message_id) AS last_message_id
                 FROM {$this->table}
                 WHERE bot_name = :activity_bot_name AND chat_id = :activity_chat_id
                   AND message_id < :activity_before_message_id AND user_id = :activity_user_id",
                [
                    ':activity_bot_name' => $this->botName,
                    ':activity_chat_id' => (string)$chatId,
                    ':activity_before_message_id' => $beforeMessageId,
                    ':activity_user_id' => (string)$row['user_id'],
                ]
            );
            $activityRows = is_object($activityStatement) && method_exists($activityStatement, 'fetchAll')
                ? $activityStatement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            $lastMessageId = (int)($activityRows[0]['last_message_id'] ?? 0);
            if ($lastMessageId <= 0) {
                continue;
            }
            $resolved[] = array_merge($row, [
                'term' => $matchedTerm,
                '_last_message_id' => $lastMessageId,
            ]);
        }
        usort($resolved, static fn(array $left, array $right): int =>
            $right['_last_message_id'] <=> $left['_last_message_id']
        );
        $bestByTerm = [];
        foreach ($resolved as $row) {
            $term = (string)$row['term'];
            if (isset($bestByTerm[$term])) {
                continue;
            }
            unset($row['_last_message_id']);
            $bestByTerm[$term] = $row;
        }
        return array_values($bestByTerm);
    }

    /**
     * @param list<array<string,mixed>> $participants
     * @return list<array<string,mixed>>
     */
    private function findEntityActivity(
        int|string $chatId,
        int $beforeMessageId,
        string $query,
        array $participants
    ): array {
        if ($participants === [] || preg_match('/бух|выпи|\bпил|пь[её]т|пьют|выжр|напил|нажрал|набубен|алко/u', mb_strtolower($query)) !== 1) {
            return [];
        }
        $activityPattern = 'пив|бар|бух|вып|выжр|литр|порт|алко|круж|бутыл|пинт|лагер|стаут|пшенич|набуб|нажир|водк|текил';
        $rows = [];
        foreach ($participants as $participant) {
            $statement = $this->db->query(
                "SELECT message_id, user_id, type, message, date
                 FROM {$this->table}
                 WHERE bot_name = :bot_name AND chat_id = :chat_id
                   AND message_id < :before_message_id AND user_id = :user_id
                   AND date >= DATE_SUB(NOW(), INTERVAL 14 DAY)
                   AND LOWER(message) REGEXP :activity_pattern
                 ORDER BY date DESC LIMIT 160",
                [
                    ':bot_name' => $this->botName,
                    ':chat_id' => (string)$chatId,
                    ':before_message_id' => $beforeMessageId,
                    ':user_id' => (string)$participant['user_id'],
                    ':activity_pattern' => $activityPattern,
                ]
            );
            $found = is_object($statement) && method_exists($statement, 'fetchAll')
                ? $statement->fetchAll(\PDO::FETCH_ASSOC)
                : [];
            foreach (is_array($found) ? $found : [] as $row) {
                $row['_participant_term'] = $participant['term'];
                $rows[] = $row;
            }
        }

        $bestByDay = [];
        foreach ($rows as $row) {
            $day = substr((string)($row['date'] ?? ''), 0, 10);
            if ($day === '') {
                continue;
            }
            $message = (string)($row['message'] ?? '');
            if (preg_match('/\bзавтра\b/u', mb_strtolower($message)) === 1) {
                continue;
            }
            $quality = (preg_match('/\d/u', $message) ? 20 : 0) +
                (preg_match('/литр|пив|бутыл|круж|пинт|порт|стаут|лагер|пшенич/u', mb_strtolower($message)) ? 10 : 0);
            if (!isset($bestByDay[$day]) || $quality > $bestByDay[$day]['_quality']) {
                $row['_quality'] = $quality;
                $bestByDay[$day] = $row;
            }
        }
        krsort($bestByDay);
        $result = array_slice(array_values($bestByDay), 0, self::MAX_ENTITY_ACTIVITY_DAYS);
        foreach ($result as &$row) {
            unset($row['_quality']);
        }
        unset($row);
        return $result;
    }

    /**
     * A conservative lower bound: consecutive calendar dates with authored
     * activity evidence, ending on the newest supported date.
     *
     * @param list<array<string,mixed>> $activity
     * @return array{days:int,from:string,to:string}|null
     */
    private function summarizeConsecutiveActivity(array $activity): ?array
    {
        $dates = array_values(array_unique(array_filter(array_map(
            static fn(array $row): string => substr((string)($row['date'] ?? ''), 0, 10),
            $activity
        ))));
        rsort($dates);
        if ($dates === []) {
            return null;
        }
        $to = new \DateTimeImmutable($dates[0]);
        $from = $to;
        foreach (array_slice($dates, 1) as $date) {
            $candidate = new \DateTimeImmutable($date);
            if ($candidate->format('Y-m-d') !== $from->modify('-1 day')->format('Y-m-d')) {
                break;
            }
            $from = $candidate;
        }
        return [
            'days' => (int)$to->diff($from)->days + 1,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
        ];
    }

    /** @return list<string> */
    private function extractMentionHandles(string $text): array
    {
        preg_match_all('/@([A-Za-z0-9_]{5,32})/u', $text, $matches);
        return array_values(array_unique($matches[1] ?? []));
    }

    /** @param list<string> $terms */
    private function usernameMatchesTerms(string $username, array $terms): bool
    {
        $username = $this->normalizeEntityToken($username);
        if (mb_strlen($username) < 4) {
            return false;
        }
        foreach ($terms as $term) {
            $term = $this->normalizeEntityToken($term);
            if (mb_strlen($term) < 4) {
                continue;
            }
            // Four normalized leading characters tolerate inflection while
            // still requiring a lexical alias signal: акула -> akula_demo.
            $stem = mb_substr($term, 0, 4);
            if (str_contains($username, $stem) || str_contains($term, mb_substr($username, 0, 4))) {
                return true;
            }
        }
        return false;
    }

    private function normalizeEntityToken(string $value): string
    {
        $value = mb_strtolower(ltrim(trim($value), '@'));
        $value = strtr($value, [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sh', 'ъ' => '',
            'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ]);
        return preg_replace('/[^a-z0-9]+/', '', $value) ?? '';
    }

    /**
     * @param array<string,array<string,mixed>> $candidates
     * @return array<string,array{user_id:mixed,user_username:string}>
     */
    private function resolveMentionedUsers(array $candidates): array
    {
        $handles = [];
        foreach ($candidates as $candidate) {
            foreach ($this->extractMentionHandles(
                (string)($candidate['message'] ?? '') . "\n" . (string)($candidate['parent_message'] ?? '')
            ) as $handle) {
                $handles[mb_strtolower($handle)] = true;
            }
        }
        if ($handles === []) {
            return [];
        }

        $placeholders = [];
        $params = [':bot_name' => $this->botName];
        foreach (array_keys($handles) as $index => $handle) {
            $placeholder = ':username_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $handle;
        }
        $statement = $this->db->query(
            "SELECT user_id, user_username FROM {$this->usersTable}
             WHERE bot_name = :bot_name
               AND LOWER(user_username) IN (" . implode(', ', $placeholders) . ')',
            $params
        );
        $rows = is_object($statement) && method_exists($statement, 'fetchAll')
            ? $statement->fetchAll(\PDO::FETCH_ASSOC)
            : [];
        $resolved = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $username = trim((string)($row['user_username'] ?? ''));
            if ($username !== '' && isset($row['user_id'])) {
                $resolved[mb_strtolower($username)] = [
                    'user_id' => $row['user_id'],
                    'user_username' => $username,
                ];
            }
        }
        return $resolved;
    }

    /** @return list<array<string,mixed>> */
    private function findPairExchanges(
        int|string $chatId,
        int $beforeMessageId,
        int|string $currentUserId,
        int|string $replyUserId
    ): array {
        $sql = "SELECT
                    m.message_id, m.user_id, m.type, m.message, m.date,
                    p.message_id AS parent_message_id, p.user_id AS parent_user_id,
                    p.type AS parent_type, p.message AS parent_message, p.date AS parent_date
                FROM {$this->table} m
                INNER JOIN {$this->table} p
                  ON p.bot_name = m.bot_name AND p.chat_id = m.chat_id
                 AND p.message_id = m.reply_to_message_id
                WHERE m.bot_name = :bot_name AND m.chat_id = :chat_id
                  AND m.message_id < :before_message_id
                  AND ((m.user_id = :current_user AND p.user_id = :reply_user)
                    OR (m.user_id = :reply_user_reverse AND p.user_id = :current_user_reverse))
                ORDER BY m.date DESC
                LIMIT " . self::MAX_PAIR_EXCHANGES;

        $statement = $this->db->query($sql, [
            ':bot_name' => $this->botName,
            ':chat_id' => (string)$chatId,
            ':before_message_id' => $beforeMessageId,
            ':current_user' => (string)$currentUserId,
            ':reply_user' => (string)$replyUserId,
            ':reply_user_reverse' => (string)$replyUserId,
            ':current_user_reverse' => (string)$currentUserId,
        ]);
        $rows = is_object($statement) && method_exists($statement, 'fetchAll')
            ? $statement->fetchAll(\PDO::FETCH_ASSOC)
            : [];
        return is_array($rows) ? $rows : [];
    }

    /** @return list<array<string,mixed>> */
    private function findReplyAuthorExamples(
        int|string $chatId,
        int $beforeMessageId,
        int|string $replyUserId
    ): array {
        $sql = "SELECT
                    m.message_id, m.user_id, m.type, m.message, m.date,
                    p.message_id AS parent_message_id, p.user_id AS parent_user_id,
                    p.type AS parent_type, p.message AS parent_message, p.date AS parent_date
                FROM {$this->table} m
                INNER JOIN {$this->table} p
                  ON p.bot_name = m.bot_name AND p.chat_id = m.chat_id
                 AND p.message_id = m.reply_to_message_id
                WHERE m.bot_name = :bot_name AND m.chat_id = :chat_id
                  AND m.user_id = :reply_user
                  AND m.message_id < :before_message_id
                  AND m.type IN ('text', 'rich_message')
                ORDER BY m.date DESC
                LIMIT " . self::MAX_AUTHOR_EXAMPLES;

        $statement = $this->db->query($sql, [
            ':bot_name' => $this->botName,
            ':chat_id' => (string)$chatId,
            ':reply_user' => (string)$replyUserId,
            ':before_message_id' => $beforeMessageId,
        ]);
        $rows = is_object($statement) && method_exists($statement, 'fetchAll')
            ? $statement->fetchAll(\PDO::FETCH_ASSOC)
            : [];
        return is_array($rows) ? $rows : [];
    }
}
