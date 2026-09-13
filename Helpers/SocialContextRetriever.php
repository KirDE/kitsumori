<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use RuntimeException;

final class SocialContextRetriever
{
    private const MAX_TERMS = 4;
    private const MAX_TOPIC_EPISODES = 4;
    private const MAX_TOPIC_CANDIDATES = 32;
    private const MAX_ENTITY_LINKS = 4;
    private const MAX_PAIR_EXCHANGES = 4;
    private const MAX_AUTHOR_EXAMPLES = 4;

    private const STOP_WORDS = [
        'а', 'без', 'бы', 'был', 'была', 'были', 'было', 'быть', 'в', 'вам', 'вас', 'весь',
        'во', 'вот', 'все', 'всего', 'вы', 'где', 'да', 'даже', 'для', 'до', 'его', 'ее',
        'если', 'есть', 'еще', 'же', 'за', 'зачем', 'здесь', 'и', 'из', 'или', 'им', 'их',
        'как', 'какая', 'какой', 'когда', 'кто', 'ли', 'мне', 'может', 'мы', 'на', 'над',
        'надо', 'наш', 'не', 'него', 'нее', 'нет', 'но', 'ну', 'о', 'об', 'он', 'она', 'они',
        'от', 'по', 'под', 'при', 'про', 'с', 'со', 'так', 'такая', 'такое', 'такой', 'там',
        'тебе', 'тебя', 'то', 'тоже', 'тот', 'ты', 'у', 'уже', 'что', 'чего', 'чем', 'эта',
        'эти', 'это', 'этот', 'я', 'the', 'this', 'that', 'what', 'who', 'with', 'from',
        'have', 'has', 'was', 'were', 'are', 'and', 'but', 'for', 'not', 'you', 'your',
        'коба', 'кобы', 'кобе', 'кобу', 'кобой', 'koba',
    ];

    private string $table;
    private string $usersTable;

    public function __construct(private object $db, string $prefix, private string $botName)
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new RuntimeException('Invalid database prefix.');
        }
        $this->table = '`' . $prefix . 'bot_messages`';
        $this->usersTable = '`' . $prefix . 'bot_users`';
    }

    /** @return list<string> */
    public static function extractTerms(string $text): array
    {
        $text = preg_replace('~https?://\S+|@[\p{L}\p{N}_]+~u', ' ', mb_strtolower($text));
        $tokens = preg_split('/[^\p{L}\p{N}_-]+/u', (string)$text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = [];
        foreach ($tokens as $token) {
            $token = trim($token, "_- ");
            if (mb_strlen($token) < 4 || in_array($token, self::STOP_WORDS, true) || preg_match('/^\d+$/', $token)) {
                continue;
            }
            $terms[$token] = true;
        }

        return array_slice(array_keys($terms), 0, self::MAX_TERMS);
    }

    /** @param list<string> $terms */
    public static function buildBooleanSearch(array $terms): string
    {
        return implode(' ', array_map(static function (string $term): string {
            // MariaDB FULLTEXT has no Russian morphology. A conservative noun/
            // adjective ending trim lets «акула» find «акулу» and «акулой».
            if (preg_match('/[а-яё]/u', $term) && mb_strlen($term) >= 5) {
                foreach (['иями', 'ями', 'ами', 'ого', 'ему', 'ому', 'ыми', 'ими', 'ой', 'ей', 'ам', 'ям', 'ах', 'ях', 'ов', 'ев', 'а', 'я', 'ы', 'и', 'у', 'ю', 'е', 'о'] as $suffix) {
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
     *               entity_links:list<array<string,mixed>>,
     *               pair_exchanges:list<array<string,mixed>>, reply_author_examples:list<array<string,mixed>>}
     */
    public function retrieve(
        int|string $chatId,
        int $beforeMessageId,
        string $text,
        int|string|null $currentUserId,
        int|string|null $replyUserId
    ): array {
        $terms = self::extractTerms($text);
        $topicEvidence = $terms === [] ? ['episodes' => [], 'entity_links' => []] : $this->findTopicEvidence(
            $chatId,
            $beforeMessageId,
            $terms
        );
        $pairExchanges = $currentUserId !== null && $replyUserId !== null &&
            (string)$currentUserId !== (string)$replyUserId
            ? $this->findPairExchanges($chatId, $beforeMessageId, $currentUserId, $replyUserId)
            : [];
        $replyAuthorExamples = $replyUserId !== null
            ? $this->findReplyAuthorExamples($chatId, $beforeMessageId, $replyUserId)
            : [];

        return [
            'terms' => $terms,
            'topic_episodes' => $topicEvidence['episodes'],
            'entity_links' => $topicEvidence['entity_links'],
            'pair_exchanges' => $pairExchanges,
            'reply_author_examples' => $replyAuthorExamples,
        ];
    }

    /**
     * Retrieve both high-relevance and recent candidates, then rerank them by
     * social evidence. Raw FULLTEXT relevance alone rewards repeated words,
     * which can hide a much stronger reply such as "@akula_demo" -> "Акула".
     *
     * @param list<string> $terms
     * @return array{episodes:list<array<string,mixed>>,entity_links:list<array<string,mixed>>}
     */
    private function findTopicEvidence(int|string $chatId, int $beforeMessageId, array $terms): array
    {
        $search = self::buildBooleanSearch($terms);
        $baseSql = "SELECT
                    m.message_id, m.user_id, m.reply_to_message_id, m.type, m.message, m.date,
                    p.message_id AS parent_message_id, p.user_id AS parent_user_id,
                    p.type AS parent_type, p.message AS parent_message,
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

        uasort($candidates, static function (array $left, array $right): int {
            $score = static function (array $row): float {
                $resolvedMention = !empty($row['_resolved_mentions']) ? 100.0 : 0.0;
                $replyEvidence = !empty($row['parent_message_id']) ? 15.0 : 0.0;
                // Cap term-frequency influence: repetition is useful, but must
                // never outweigh a resolved participant mention.
                $fulltext = min(max((float)($row['relevance'] ?? 0), 0.0), 10.0);
                return $resolvedMention + $replyEvidence + $fulltext;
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
                    p.type AS parent_type, p.message AS parent_message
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
                    p.type AS parent_type, p.message AS parent_message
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
