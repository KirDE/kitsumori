<?php

declare(strict_types=1);

use kirde\KobametalBot\BabymetalFeed;

require __DIR__ . '/../BabymetalFeed.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assert(!BabymetalFeed::isRelevantVideo('Damage Crown (Remastered) / For Fans of BABYMETAL', 'ViktorMusic'), 'ViktorMusic must be excluded');
$assert(BabymetalFeed::isRelevantVideo('BABYMETAL live at Summer Sonic 2026', 'Fan Channel'), 'current relevant video must pass');
$assert(!BabymetalFeed::isRelevantVideo('BABYMETAL reaction', 'Fan Channel'), 'reaction must be excluded');
$assert(!BabymetalFeed::isRelevantVideo('BABYMETAL live 2025', 'Fan Channel'), 'old video must be excluded');

$item = ['source' => 'YouTube', 'author' => 'Author', 'title' => 'BABYMETAL Test'];
$assert(BabymetalFeed::stableItemKey($item) === sha1('youtube|author|babymetal test'), 'legacy fallback key compatibility failed');
$video = $item + ['id' => 'youtube:abc123'];
$assert(BabymetalFeed::stableItemKey($video) === sha1('youtube|youtube:abc123'), 'YouTube ID key failed');
$formatted = BabymetalFeed::formatItem($item + ['text' => 'Different text', 'url' => 'https://example.com/?a=1&b=2']);
$assert(str_contains($formatted, '<b>BABYMETAL Test</b>'), 'title formatting failed');
$assert(str_contains($formatted, 'a=1&amp;b=2'), 'URL escaping failed');

fwrite(STDOUT, "babymetal_feed_tests=ok\n");
