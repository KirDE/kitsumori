<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use League\CommonMark\Delimiter\Delimiter;
use League\CommonMark\Delimiter\DelimiterInterface;
use League\CommonMark\Delimiter\Processor\CacheableDelimiterProcessorInterface;
use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

final class TelegramSpoiler extends AbstractInline {}

/** Parse Telegram's ||…|| alongside CommonMark emphasis, outside code and escaped text. */
final class TelegramSpoilerProcessor implements CacheableDelimiterProcessorInterface, InlineParserInterface, NodeRendererInterface
{
    public function getOpeningCharacter(): string { return '|'; }
    public function getClosingCharacter(): string { return '|'; }
    public function getMinLength(): int { return 2; }

    // Telegram pairs are not emphasis. Punctuation next to an answer must
    // not change a closing delimiter into an opening one, or vice versa.
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('(?<!\|)\|{2}(?:\|{2})?(?!\|)');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $run = $inlineContext->getFullMatch();
        $length = strlen($run);
        $canClose = !preg_match('/\s/u', $cursor->peek(-1) ?? "\n");
        $canOpen = !preg_match('/\s/u', $cursor->peek($length) ?? "\n");
        if (!$canOpen && !$canClose) {
            return false;
        }
        $cursor->advanceBy($length);
        $node = new Text($run, ['delim' => true]);
        $inlineContext->getContainer()->appendChild($node);
        $inlineContext->getDelimiterStack()->push(new Delimiter('|', $length, $node, $canOpen, $canClose, $cursor->getPosition()));
        return true;
    }

    public function getDelimiterUse(DelimiterInterface $opener, DelimiterInterface $closer): int
    {
        // Never consume a partial pair or nest wrappers for a long run of pipes.
        return $opener->getLength() === 2 && $this->closesPair($closer) ? 2 : 0;
    }

    private function closesPair(DelimiterInterface $closer): bool
    {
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
