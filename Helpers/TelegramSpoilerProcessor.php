<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use League\CommonMark\Delimiter\DelimiterInterface;
use League\CommonMark\Delimiter\Processor\DelimiterProcessorInterface;
use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

final class TelegramSpoiler extends AbstractInline {}

/** Parse Telegram's ||…|| alongside CommonMark emphasis, outside code and escaped text. */
final class TelegramSpoilerProcessor implements DelimiterProcessorInterface, NodeRendererInterface
{
    public function getOpeningCharacter(): string { return '|'; }
    public function getClosingCharacter(): string { return '|'; }
    public function getMinLength(): int { return 2; }

    public function getDelimiterUse(DelimiterInterface $opener, DelimiterInterface $closer): int
    {
        return 2;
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
