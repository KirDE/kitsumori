<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use League\CommonMark\Delimiter\DelimiterInterface;
use League\CommonMark\Delimiter\Processor\CacheableDelimiterProcessorInterface;
use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

final class TelegramSpoiler extends AbstractInline {}

/** Parse Telegram's ||…|| alongside CommonMark emphasis, outside code and escaped text. */
final class TelegramSpoilerProcessor implements CacheableDelimiterProcessorInterface, NodeRendererInterface
{
    public function getOpeningCharacter(): string { return '|'; }
    public function getClosingCharacter(): string { return '|'; }
    public function getMinLength(): int { return 2; }

    public function getDelimiterUse(DelimiterInterface $opener, DelimiterInterface $closer): int
    {
        // CommonMark can revisit a partially consumed run. Never subtract
        // two from a single pipe or nest wrappers for a long run of pipes.
        return $opener->getLength() === 2 && $this->closesPair($closer) ? 2 : 0;
    }

    private function closesPair(DelimiterInterface $closer): bool
    {
        // Between adjacent spoilers the middle run closes one and opens the next.
        return $closer->getLength() === 2 || ($closer->getLength() === 4 && $closer->canOpen());
    }

    public function getCacheKey(DelimiterInterface $closer): string
    {
        return $this->closesPair($closer) ? '|pair' : '|other';
    }

    public function process(AbstractStringContainer $opener, AbstractStringContainer $closer, int $delimiterUse): void
    {
        $spoiler = new TelegramSpoiler();
        while (($child = $opener->next()) !== null && $child !== $closer) {
            $spoiler->appendChild($child);
        }
        $opener->insertAfter($spoiler);
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): \Stringable
    {
        TelegramSpoiler::assertInstanceOf($node);
        return new HtmlElement('tg-spoiler', [], $childRenderer->renderNodes($node->children()));
    }
}
