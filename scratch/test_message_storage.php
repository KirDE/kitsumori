<?php

require_once __DIR__ . '/../Helpers/StringsHelper.php';
require_once __DIR__ . '/../IncomingMessage.php';
require_once __DIR__ . '/../Stats.php';

use kirde\KobametalBot\Helpers\StringsHelper;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Stats;

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $label . " failed\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$caption = 'Источник';
$hiddenUrl = 'https://example.com/story';
$input = json_encode([
    'update_id' => 1,
    'message' => [
        'message_id' => 10,
        'from' => ['id' => 20],
        'chat' => ['id' => -30],
        'date' => 1,
        'photo' => [
            ['file_id' => 'small'],
            ['file_id' => 'best-photo'],
        ],
        'caption' => $caption,
        'caption_entities' => [
            ['type' => 'text_link', 'offset' => 0, 'length' => 8, 'url' => $hiddenUrl],
            ['type' => 'text_link', 'offset' => 0, 'length' => 8, 'url' => $hiddenUrl],
        ],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$incoming = new IncomingMessage('test_bot', $input);
assertSameValue('photo', $incoming->type, 'photo type');
assertSameValue('best-photo', StringsHelper::extractStoredFileId($incoming->dbMessage), 'envelope file ID');
assertSameValue($caption . "\n" . $hiddenUrl, StringsHelper::extractStoredText($incoming->dbMessage), 'caption and hidden URL');
assertSameValue('photo:file:best-photo', StringsHelper::getComboMessageKey($incoming->dbMessage, 'photo'), 'photo combo key uses file ID');

$uncaptionedPhotoA = StringsHelper::buildStoredMediaMessage('photo-a', []);
$uncaptionedPhotoB = StringsHelper::buildStoredMediaMessage('photo-b', []);
assertSameValue(false, StringsHelper::getComboMessageKey($uncaptionedPhotoA, 'photo') === StringsHelper::getComboMessageKey($uncaptionedPhotoB, 'photo'), 'different uncaptioned photos do not match');
assertSameValue(true, StringsHelper::getComboMessageKey($uncaptionedPhotoA, 'photo') === StringsHelper::getComboMessageKey($uncaptionedPhotoA, 'photo'), 'same uncaptioned photo matches');
$captionedPhotoA = StringsHelper::buildStoredMediaMessage('captioned-photo-a', ['caption' => 'same caption']);
$captionedPhotoB = StringsHelper::buildStoredMediaMessage('captioned-photo-b', ['caption' => 'same caption']);
assertSameValue(false, StringsHelper::getComboMessageKey($captionedPhotoA, 'photo') === StringsHelper::getComboMessageKey($captionedPhotoB, 'photo'), 'different photos with the same caption do not match');
assertSameValue('photo:file:legacy-file-id', StringsHelper::getComboMessageKey('legacy-file-id', 'photo'), 'legacy photo combo key');
assertSameValue('legacy-file-id', StringsHelper::extractStoredFileId('legacy-file-id'), 'legacy file ID');
assertSameValue('legacy text', StringsHelper::extractStoredText('legacy text'), 'legacy text');
assertSameValue('{"other":"json"}', StringsHelper::extractStoredText('{"other":"json"}'), 'unrelated JSON');

$rich = json_encode(['blocks' => [['text' => 'Rich text'], ['markdown' => 'https://example.org']]], JSON_UNESCAPED_SLASHES);
assertSameValue("Rich text\nhttps://example.org", StringsHelper::getPlainMessageText($rich, 'rich_message'), 'legacy rich message');
$mixedRich = [
    'blocks' => [
        [
            'content' => [
                'Жемчужно-белая броня, ',
                ['bold' => ['text' => 'EVA-00 «Хитрая»']],
                ', чёрные сочленения и алые линии.',
            ],
        ],
        'Стройный боевой мех, а не девушка в механической броне.',
        [
            'content' => [
                'Длинные ноги, наплечники и ',
                ['strong' => ['text' => 'лисий силуэт шлема']],
                '.',
            ],
        ],
    ],
];
assertSameValue(
    "Жемчужно-белая броня,\nEVA-00 «Хитрая»\n, чёрные сочленения и алые линии.\nСтройный боевой мех, а не девушка в механической броне.\nДлинные ноги, наплечники и\nлисий силуэт шлема\n.",
    StringsHelper::flattenRichMessage($mixedRich),
    'mixed rich message keeps plain string nodes around formatted text'
);
$richReplyInput = json_encode([
    'update_id' => 3,
    'message' => [
        'message_id' => 849506,
        'from' => ['id' => 810000036],
        'chat' => ['id' => -1009000000004],
        'date' => 1790030000,
        'text' => '/i',
        'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 2]],
        'reply_to_message' => [
            'message_id' => 849505,
            'rich_message' => $mixedRich,
        ],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$richReply = new IncomingMessage('test_bot', $richReplyInput);
assertSameValue(
    StringsHelper::flattenRichMessage($mixedRich),
    $richReply->data['message']['reply_to_message']['text'] ?? null,
    'reply rich message is normalized for downstream commands'
);
assertSameValue('same words', StringsHelper::getComboMessageKey('same words', 'text'), 'text combo key uses text');
assertSameValue(['word_jojo'], Stats::detectSpecialWords('Джо Джо'), 'JoJo special-word detection');
assertSameValue(['word_jojo'], Stats::detectSpecialWords('jojo'), 'compact JoJo special-word detection');
assertSameValue(true, Stats::isSystemUserId(777000), 'Telegram service user is excluded from statistics');
assertSameValue(false, Stats::isSystemUserId(777001), 'regular users remain in statistics');

$communityJoinedInput = json_encode([
    'update_id' => 2,
    'message' => [
        'message_id' => 838641,
        'from' => ['id' => 810000034],
        'chat' => ['id' => -1009000000004],
        'date' => 1789140069,
        'community_chat_joined' => [
            'community' => [
                'id' => 8900000000010,
                'name' => 'Example Community',
            ],
        ],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$communityJoined = new IncomingMessage('test_bot', $communityJoinedInput);
assertSameValue('community_chat_joined', $communityJoined->type, 'community join type');
assertSameValue(
    ['community' => ['id' => 8900000000010, 'name' => 'Example Community']],
    json_decode($communityJoined->dbMessage, true),
    'community join payload'
);

$visibleUrl = 'https://example.net';
assertSameValue(
    $visibleUrl,
    StringsHelper::extractTextWithLinks([
        'text' => $visibleUrl,
        'entities' => [['type' => 'text_link', 'url' => $visibleUrl]],
    ]),
    'visible URL is not duplicated'
);

echo "message storage tests passed\n";
