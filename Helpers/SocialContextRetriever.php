<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use RuntimeException;

final class SocialContextRetriever
{
    private const MAX_TERMS = 4;
    private const MAX_TOPIC_EPISODES = 4;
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

    public function __construct(private object $db, string $prefix, private string $botName)
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new RuntimeException('Invalid database prefix.');
        }
        $this->table = '`' . $prefix . 'bot_messages`';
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
        $topicEpisodes = $terms === [] ? [] : $this->findTopicEpisodes(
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
            'topic_episodes' => $topicEpisodes,
            'pair_exchanges' => $pairExchanges,
            'reply_author_examples' => $replyAuthorExamples,
        ];
    }

    /** @param list<string> $terms @return list<array<string,mixed>> */
    private function findTopicEpisodes(int|string $chatId, int $beforeMessageId, array $terms): array
    {
        $search = self::buildBooleanSearch($terms);
        $sql = "SELECT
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
                  AND MATCH(m.message) AGAINST (:search_match IN BOOLEAN MODE)
                ORDER BY relevance DESC, m.date DESC
                LIMIT " . self::MAX_TOPIC_EPISODES;

        $statement = $this->db->query($sql, [
            ':search' => $search,
            ':search_match' => $search,
            ':bot_name' => $this->botName,
            ':chat_id' => (string)$chatId,
            ':before_message_id' => $beforeMessageId,
        ]);
        $rows = is_object($statement) && method_exists($statement, 'fetchAll')
            ? $statement->fetchAll(\PDO::FETCH_ASSOC)
            : [];
        return is_array($rows) ? $rows : [];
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
