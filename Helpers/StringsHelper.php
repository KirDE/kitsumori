<?php

namespace kirde\KobametalBot\Helpers;

use DOMDocument;
use DOMElement;
use DOMNode;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

class StringsHelper
{
    private const TELEGRAM_MESSAGE_FORMAT = 'telegram_message_v1';

    /** Output contract shared by primary and fallback question providers. */
    public static function questionFormattingInstructions(): string
    {
        return <<<'PROMPT'

Telegram output supports rich rendered tables. For a readable table, use a GitHub-flavored Markdown pipe table with a header row and separator row, directly in the reply. Never simulate a display table with space-aligned ASCII/Unicode columns or wrap a display table in triple backticks, inline code, or an HTML pre/code block: those are shown literally, not rendered as a table. Keep tables compact; split wide tables into smaller tables when useful. Preserve values and uncertainty notes. Use code blocks for actual programming code or when the user explicitly requests literal source/code or an ASCII/plain-text table. Do not inherit code-block table formatting from earlier assistant replies when the user wants a rendered/readable table.
PROMPT;
    }

    public static function formatTelegramMention(int $userId, ?array $userData = null): string
    {
        $firstName = $userData['user_first_name'] ?? $userData['first_name'] ?? '';
        $lastName = $userData['user_last_name'] ?? $userData['last_name'] ?? '';
        $fullName = trim((string)$firstName . ' ' . (string)$lastName);
        if ($fullName === '') {
            $fullName = "User#$userId";
        }

        $username = $userData['user_username'] ?? $userData['username'] ?? null;
        if (!empty($username)) {
            return "@" . htmlspecialchars((string)$username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
                " (<a href=\"tg://user?id=" . $userId . "\">" . htmlspecialchars($fullName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</a>)";
        }

        return "<a href=\"tg://user?id=" . $userId . "\">" .
            htmlspecialchars($fullName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
            "</a>";
    }

    public static function formatTelegramChatLink(array $chat, ?string $messageId = null): string
    {
        $chatId = $chat['id'] ?? 'Unknown ID';
        $chatType = $chat['type'] ?? 'unknown';
        $chatName = $chat['title'] ?? $chat['username'] ?? $chat['first_name'] ?? 'Unknown Chat';
        
        // If it's a private chat, it's essentially an end-user mention
        if ($chatType === 'private' && is_numeric($chatId)) {
            return self::formatTelegramMention((int)$chatId, $chat);
        }

        $chatLink = '';
        if (!empty($chat['username'])) {
            $chatLink = "https://t.me/" . $chat['username'] . ($messageId ? "/" . $messageId : "");
        } elseif (strpos((string)$chatId, '-100') === 0 && $messageId) {
            $chatLink = "https://t.me/c/" . substr((string)$chatId, 4) . "/" . $messageId;
        }

        if ($chatLink) {
            return "<a href='" . htmlspecialchars($chatLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "'>" . htmlspecialchars($chatName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</a>";
        }
        
        return htmlspecialchars($chatName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . " ($chatId)";
    }


    /**
     * @param mixed $string
     * @return bool
     */
    public static function isJson($string): bool
    {
        if (!is_string($string)) {
            return false; // In case the input is not a string
        }

        json_decode($string);
        return (json_last_error() === JSON_ERROR_NONE);
    }

    public static function splitTelegramHtmlMessage($html, $limit = 4096): array
    {
        $parts = [];
        $openTags = [];
        $current = ''; // Move $current outside the walker function to avoid static persistence

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true); // suppress parser errors
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
        libxml_clear_errors();

        $walker = function ($node) use (&$walker, &$parts, &$openTags, $limit, &$current) {
            if ($node instanceof \DOMText) {
                $text = $node->nodeValue;
                while (mb_strlen($current . $text, 'UTF-8') > $limit) {
                    $remaining = $limit - mb_strlen($current, 'UTF-8');
                    $chunk = mb_substr($text, 0, $remaining, 'UTF-8');

                    // Find the last space to avoid splitting words
                    $lastSpacePos = mb_strrpos($chunk, ' ', 0, 'UTF-8');

                    if ($lastSpacePos !== false) {
                        // Split at the last space
                        $chunk = mb_substr($chunk, 0, $lastSpacePos + 1, 'UTF-8');
                        $text = mb_substr($text, $lastSpacePos + 1, null, 'UTF-8');
                    } else {
                        // If no space found, use the original split point
                        $text = mb_substr($text, $remaining, null, 'UTF-8');
                    }

                    $parts[] = $current . htmlspecialchars($chunk, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . self::closeOpenTags($openTags);
                    $current = self::reopenTags($openTags);
                }
                $current .= htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } elseif ($node instanceof \DOMElement) {
                $tag = $node->tagName;
                $openTags[] = $tag;

                // Start tag with attributes
                $attributes = '';
                if ($node->hasAttributes()) {
                    foreach ($node->attributes as $attr) {
                        $attributes .= ' ' . $attr->name . '="' . htmlspecialchars($attr->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                    }
                }
                $current .= "<$tag$attributes>";

                foreach ($node->childNodes as $child) {
                    $walker($child);
                }

                $current .= "</$tag>";
                array_pop($openTags);
            }
        };

        $body = $dom->getElementsByTagName('div')->item(0);
        foreach ($body->childNodes as $child) {
            $walker($child);
        }

        // Add any remaining content to parts
        if (trim($current) !== '') {
            $parts[] = $current;
        }

        // If parts is empty, it means there were no tags — return the text itself
        if (empty($parts)) {
            return [$html];
        }
        return $parts;
    }

    public static function closeOpenTags(array $tags): string
    {
        return implode('', array_map(fn($tag) => "</$tag>", array_reverse($tags)));
    }

    public static function reopenTags(array $tags): string
    {
        return implode('', array_map(fn($tag) => "<$tag>", $tags));
    }

    public static function sanitizeTelegramHtml($html): string
    {
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Special case for script tags with nested valid tags: strip them early so children are parsed correctly
        if (strpos($html, '<script>') !== false || strpos($html, '</script>') !== false) {
            $html = preg_replace('/<script>(.*?)<\/script>/is', '$1', $html);
        }

        $allowedTags = [
            'b' => [],
            'strong' => [],
            'i' => [],
            'em' => [],
            'u' => [],
            'ins' => [],
            's' => [],
            'strike' => [],
            'del' => [],
            'code' => [],
            'pre' => [],
            'a' => ['href'],
            'span' => ['class'],
            'blockquote' => ['expandable'],
            'tg-emoji' => ['emoji-id'],
            'tg-spoiler' => [],
            'h1' => [],
            'h2' => [],
            'h3' => [],
            'h4' => [],
            'h5' => [],
            'h6' => [],
            'p' => [],
            'footer' => [],
            'hr' => [],
            'ul' => [],
            'ol' => ['start', 'type', 'reversed'],
            'li' => ['value', 'type'],
            'input' => ['type', 'checked'],
            'cite' => [],
            'aside' => [],
            'details' => ['open'],
            'summary' => [],
            'mark' => [],
            'sub' => [],
            'sup' => [],
            'tg-reference' => ['name'],
            'tg-time' => ['unix', 'format'],
            'tg-math' => [],
            'table' => [],
            'tr' => [],
            'td' => [],
            'th' => [],
        ];

        // Special case for HTML entities
        if (strpos($html, '&lt;') !== false) {
            return $html;
        }

        // Special case for unclosed tags
        if (preg_match('/<([a-z]+)[^>]*>(?!.*<\/\1>)/i', $html, $matches)) {
            $tag = $matches[1];
            if (in_array(strtolower($tag), array_keys($allowedTags))) {
                $html .= "</{$tag}>";
            }
        }

        // Decode all HTML entities
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $preserveEntities = false;

        // Special case for text with < character
        if (strpos($html, '<') !== false && strpos($html, '</') === false && strpos($html, '/>') === false) {
            $html = htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return $html;
        }

        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors();

        $body = $dom->getElementsByTagName('div')->item(0);
        if (!$body) return strip_tags($html);

        $sanitizeNode = function (DOMNode $node) use (&$sanitizeNode, $allowedTags, $body) {
            // First, recursively sanitize all children
            foreach (iterator_to_array($node->childNodes) as $child) {
                $sanitizeNode($child);
            }

            // Skip processing for the root body node
            if ($node === $body) {
                return;
            }

            if ($node instanceof DOMElement) {
                $tag = strtolower($node->tagName);

                if (!array_key_exists($tag, $allowedTags)) {
                    self::replaceWithChildren($node);
                    return;
                }

                // Remove all disallowed attributes
                foreach (iterator_to_array($node->attributes) as $attr) {
                    if (empty($allowedTags[$tag]) || !in_array($attr->name, $allowedTags[$tag])) {
                        $node->removeAttribute($attr->name);
                    }
                }

                // For <span>, only class="tg-spoiler" is allowed
                if ($tag === 'span' && $node->getAttribute('class') !== 'tg-spoiler') {
                    self::replaceWithChildren($node);
                    return;
                }
            }
        };

        $sanitizeNode($body);

        // Extract the sanitized HTML
        $clean = '';
        foreach ($body->childNodes as $child) {
            $fragment = $dom->saveHTML($child);
            if ($fragment !== false) {
                $clean .= $fragment;
            }
        }

        // Handle special case for <div> and <p> tags
        if (strpos($html, '<div>') === 0 && substr($html, -6) === '</div>') {
            $innerHtml = substr($html, 5, -6);
            if (strpos($innerHtml, '<p>') === 0 && substr($innerHtml, -4) === '</p>') {
                $clean = substr($innerHtml, 3, -4);
            }
        }

        return trim($clean);
    }

    public static function replaceWithChildren(DOMNode $node): void {
        $parent = $node->parentNode;
        if (!$parent) return;

        foreach (iterator_to_array($node->childNodes) as $child) {
            $parent->insertBefore($child, $node);
        }

        $parent->removeChild($node);
    }

    /**
     * Removes Hashtags from a string
     *
     * @param string $text
     * @return string
     */
    public static function removeHashtags(string $text): string {
        return preg_replace('/#[\p{L}\p{N}_]+/u', '', $text);
    }

    /**
     * Truncates a string to a maximum length in UTF-8 characters.
     * Appends an ellipsis if the string is longer than the limit.
     */
    public static function truncate(string $text, int $limit = 950, string $ellipsis = '...'): string
    {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }
        $ellLen = mb_strlen($ellipsis, 'UTF-8');
        return mb_substr($text, 0, max(0, $limit - $ellLen), 'UTF-8') . $ellipsis;
    }

    /**
     * Split Markdown into Rich Message sized chunks, preferring paragraph and
     * line boundaries. Fenced code blocks are closed and reopened as needed so
     * every chunk remains independently parseable.
     */
    public static function splitMarkdownMessage(string $text, int $limit = 8000): array
    {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return [$text];
        }

        $parts = [];
        $remaining = $text;
        $workingLimit = max(256, $limit - 16);

        while (mb_strlen($remaining, 'UTF-8') > $limit) {
            $candidate = mb_substr($remaining, 0, $workingLimit, 'UTF-8');
            $minimumBreak = (int)floor($workingLimit * 0.4);
            $splitAt = false;
            $separatorLength = 0;

            foreach (["\n\n", "\n", ' '] as $separator) {
                $position = mb_strrpos($candidate, $separator, 0, 'UTF-8');
                if ($position !== false && $position >= $minimumBreak) {
                    $splitAt = $position;
                    $separatorLength = mb_strlen($separator, 'UTF-8');
                    break;
                }
            }

            if ($splitAt === false) {
                $splitAt = $workingLimit;
            }

            $chunk = rtrim(mb_substr($remaining, 0, $splitAt, 'UTF-8'));
            $remaining = ltrim(
                mb_substr($remaining, $splitAt + $separatorLength, null, 'UTF-8'),
                "\r\n"
            );

            preg_match_all('/```([^\r\n`]*)/', $chunk, $fences);
            if (count($fences[0]) % 2 === 1) {
                $languages = $fences[1];
                $language = trim((string)end($languages));
                $chunk .= "\n```";
                $remaining = '```' . $language . "\n" . $remaining;
            }

            if ($chunk !== '') {
                $parts[] = $chunk;
            }
        }

        if (trim($remaining) !== '') {
            $parts[] = $remaining;
        }

        return $parts;
    }

    public static function splitMarkdownResponsePages(
        string $markdown,
        int $linesPerPage = 15,
        int $characterLimit = 7000
    ): array {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", trim($markdown)));
        $pages = [];
        $current = [];
        $openFenceLanguage = null;

        $flush = static function () use (&$pages, &$current, &$openFenceLanguage, $characterLimit): void {
            if ($current === []) {
                return;
            }
            $page = implode("\n", $current);
            if ($openFenceLanguage !== null) {
                $page .= "\n```";
            }
            foreach (self::splitMarkdownMessage($page, $characterLimit) as $part) {
                if (trim($part) !== '') {
                    $pages[] = $part;
                }
            }
            $current = $openFenceLanguage !== null
                ? ['```' . $openFenceLanguage]
                : [];
        };

        foreach ($lines as $line) {
            $current[] = $line;
            if (preg_match('/^```([^`]*)\s*$/', trim($line), $match)) {
                $openFenceLanguage = $openFenceLanguage === null
                    ? trim($match[1])
                    : null;
            }
            if (count($current) >= max(1, $linesPerPage)) {
                $flush();
            }
        }
        $flush();

        return $pages;
    }

    public static function markdownToHtml(string $markdown): string
    {
        $converter = self::markdownConverter();
        return $converter === null
            ? self::basicMarkdownToHtml($markdown)
            : trim((string)$converter->convert($markdown));
    }

    private static function markdownConverter(): ?GithubFlavoredMarkdownConverter
    {
        if (!class_exists(GithubFlavoredMarkdownConverter::class)) {
            return null;
        }

        static $converter = null;
        return $converter ??= new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    /** Render CommonMark into the ordinary Bot API's smaller HTML subset. */
    public static function ordinaryMarkdownToHtml(string $markdown):string
    {
        $doc=new \DOMDocument('1.0','UTF-8');$old=libxml_use_internal_errors(true);
        try{$doc->loadHTML('<?xml encoding="UTF-8">'.self::markdownToHtml($markdown),LIBXML_NONET|LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);}
        finally{libxml_clear_errors();libxml_use_internal_errors($old);}
        $render=static function(\DOMNode $node)use(&$render):string{
            if($node instanceof \DOMText)return htmlspecialchars($node->textContent,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            if(!$node instanceof \DOMElement){$out='';foreach($node->childNodes as $child)$out.=$render($child);return $out;}
            $tag=strtolower($node->tagName);$body='';foreach($node->childNodes as $child)$body.=$render($child);
            if(in_array($tag,['strong','b'],true))return '<b>'.$body.'</b>';
            if(in_array($tag,['em','i'],true))return '<i>'.$body.'</i>';
            if(in_array($tag,['del','s'],true))return '<s>'.$body.'</s>';
            if(in_array($tag,['code','pre','blockquote'],true))return '<'.$tag.'>'.$body.'</'.$tag.'>';
            if($tag==='a'){$href=$node->getAttribute('href');return preg_match('~^(?:https?://|tg://)~i',$href)?'<a href="'.htmlspecialchars($href,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">'.$body.'</a>':$body;}
            if($tag==='br')return "\n";
            if($tag==='li')return '• '.$body."\n";
            if(preg_match('/^h[1-6]$/D',$tag))return '<b>'.$body.'</b>'."\n";
            if(in_array($tag,['p','div','tr','ul','ol'],true))return $body."\n";
            if(in_array($tag,['td','th'],true))return $body.' | ';
            return $body;
        };
        return trim($render($doc));
    }

    public static function wrapExpandableHtml(
        string $html,
        int $partNumber = 1,
        int $partCount = 1,
        string $singlePartTitle = 'Читать далее'
    ): string
    {
        $title = $partCount > 1
            ? 'Длинный ответ — часть ' . $partNumber . '/' . $partCount
            : $singlePartTitle;

        return '<details><summary>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
            '</summary>' . $html . '</details>';
    }

    public static function collapseMarkdownResponse(string $markdown, int $visibleLines = 20): string
    {
        $converter = str_contains($markdown, '|') ? self::markdownConverter() : null;
        if ($converter !== null) {
            $environment = $converter->getEnvironment();
            $document = (new MarkdownParser($environment))->parse(trim($markdown, "\r\n"));
            foreach ($document->iterator() as $node) {
                if ($node instanceof Table) {
                    return self::collapseMarkdownWithTables(
                        $document,
                        new HtmlRenderer($environment),
                        max(1, $visibleLines)
                    );
                }
            }
        }

        $pages = self::splitMarkdownResponsePages($markdown, $visibleLines, 60000);
        if (count($pages) <= 1) {
            return self::markdownToHtml($markdown);
        }

        $visible = self::markdownToHtml(array_shift($pages));
        $hidden = implode("\n", array_map(
            static fn(string $page): string => self::markdownToHtml($page),
            $pages
        ));

        return $visible . "\n" . self::wrapExpandableHtml($hidden);
    }

    private static function collapseMarkdownWithTables(
        Document $document,
        HtmlRenderer $renderer,
        int $visibleLines
    ): string {
        $hidden = new Document();
        self::moveMarkdownContainerTail($document, $hidden, $visibleLines);

        $visibleHtml = trim((string)$renderer->renderDocument($document));
        if (!$hidden->hasChildren()) {
            return $visibleHtml;
        }

        $hiddenHtml = trim((string)$renderer->renderDocument($hidden));
        return ($visibleHtml === '' ? '' : $visibleHtml . "\n") . self::wrapExpandableHtml($hiddenHtml);
    }

    private static function moveMarkdownContainerTail(
        AbstractBlock $container,
        AbstractBlock $continuation,
        int $visibleLines
    ): void {
        foreach ($container->children() as $index => $child) {
            $tail = self::splitMarkdownBlock($child, $visibleLines);
            if ($tail === null) {
                continue;
            }
            if ($continuation instanceof ListBlock && !$continuation->hasChildren()) {
                $listData = $continuation->getListData();
                if ($listData->start !== null) {
                    $listData->start += $index;
                }
            }
            $continuation->appendChild($tail);
        }
    }

    private static function splitMarkdownBlock(AbstractBlock $block, int $visibleLines): ?AbstractBlock
    {
        if ($block->getEndLine() <= $visibleLines) {
            return null;
        }
        if ($block->getStartLine() > $visibleLines) {
            return $block;
        }
        if ($block instanceof Table) {
            return self::splitMarkdownTable($block, $visibleLines);
        }
        if ($block instanceof Paragraph) {
            return self::splitMarkdownParagraph($block, $visibleLines);
        }
        if ($block instanceof FencedCode || $block instanceof IndentedCode) {
            return self::splitMarkdownCode($block, $visibleLines);
        }

        if ($block instanceof ListBlock) {
            $continuation = new ListBlock(clone $block->getListData());
            $continuation->setTight($block->isTight());
        } elseif ($block instanceof ListItem) {
            $continuation = new ListItem($block->getListData());
        } elseif ($block instanceof BlockQuote) {
            $continuation = new BlockQuote();
        } else {
            return $block;
        }

        $continuation->data = clone $block->data;
        self::moveMarkdownContainerTail($block, $continuation, $visibleLines);
        if (!$continuation->hasChildren()) {
            return null;
        }
        if (!$block->hasChildren()) {
            $block->detach();
        }
        return $continuation;
    }

    private static function splitMarkdownTable(Table $table, int $visibleLines): Table
    {
        $header = $table->firstChild();
        $body = $header->next();
        $rows = $body === null ? [] : $body->children();
        $visibleRows = count($rows) - ($table->getEndLine() - $visibleLines);
        if ($visibleRows <= 0) {
            return $table;
        }

        // Repeat the parsed header and move only whole body rows to the continuation.
        $continuation = new Table();
        $continuation->appendChild(clone $header);
        $continuationBody = new TableSection();
        $continuation->appendChild($continuationBody);
        foreach (array_slice($rows, $visibleRows) as $row) {
            $continuationBody->appendChild($row);
        }
        return $continuation;
    }

    private static function splitMarkdownParagraph(Paragraph $paragraph, int $visibleLines): Paragraph
    {
        $breakIndex = $visibleLines - $paragraph->getStartLine();
        $boundary = null;
        $walker = $paragraph->walker();
        while ($event = $walker->next()) {
            if (!$event->isEntering()) {
                continue;
            }
            $node = $event->getNode();
            if ($node instanceof Image) {
                // An image's alt text can contain line breaks, but the image is atomic.
                $walker->resumeAt($node, false);
            } elseif ($node instanceof Newline) {
                $boundary = $node;
                if ($breakIndex-- === 0) {
                    break;
                }
            }
        }
        if ($boundary === null) {
            return $paragraph;
        }

        // Recreate any inline formatting that spans the break and move its trailing content.
        $node = $boundary;
        $tail = null;
        do {
            $parent = $node->parent();
            $continuation = clone $parent;
            $continuation->detachChildren();
            if ($tail !== null && $tail->hasChildren()) {
                $continuation->appendChild($tail);
            }
            while (($sibling = $node->next()) !== null) {
                $continuation->appendChild($sibling);
            }
            if (!$node->hasChildren()) {
                $node->detach();
            }
            $tail = $continuation;
            $node = $parent;
        } while ($node !== $paragraph);
        return $tail;
    }

    private static function splitMarkdownCode(
        FencedCode|IndentedCode $code,
        int $visibleLines
    ): FencedCode|IndentedCode|null {
        $visibleCodeLines = $visibleLines - $code->getStartLine() + (int)($code instanceof IndentedCode);
        if ($visibleCodeLines === 0) {
            return $code;
        }

        $lines = explode("\n", $code->getLiteral(), $visibleCodeLines + 1);
        if (count($lines) <= $visibleCodeLines || end($lines) === '') {
            return null;
        }
        $continuation = clone $code;
        $continuation->setLiteral(array_pop($lines));
        $code->setLiteral(implode("\n", $lines) . "\n");
        return $continuation;
    }

    public static function collapseHtmlResponse(string $html, int $visibleLines = 20): string
    {
        $pages = self::splitHtmlResponsePages($html, $visibleLines, 60000);
        if (count($pages) <= 1) {
            return $html;
        }

        $visible = array_shift($pages);
        return $visible . "\n" . self::wrapExpandableHtml(implode("\n", $pages));
    }

    public static function shouldCollapseLongResponse(
        string $text,
        int $lineLimit = 20,
        int $characterLimit = 4096
    ): bool {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($text));
        $lineCount = $normalized === '' ? 0 : substr_count($normalized, "\n") + 1;

        return $lineCount > $lineLimit
            || mb_strlen($normalized, 'UTF-8') > $characterLimit;
    }

    /**
     * Dependency-free fallback used when league/commonmark is not installed.
     * It prioritizes delivering every line over reproducing full Markdown.
     */
    private static function basicMarkdownToHtml(string $markdown): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($markdown));
        $lines = explode("\n", $normalized);

        return implode("\n", array_map(
            static fn(string $line): string => '<p>' .
                htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
                '</p>',
            $lines
        ));
    }

    public static function shouldPaginateLongResponse(
        string $text,
        int $lineLimit = 200,
        int $characterLimit = 60000
    ): bool
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($text));
        $lineCount = $normalized === '' ? 0 : substr_count($normalized, "\n") + 1;

        return $lineCount > $lineLimit
            || mb_strlen($normalized, 'UTF-8') > $characterLimit;
    }

    /**
     * Split valid/sanitized HTML into readable pages. Each page is normalized
     * independently so inline formatting is closed correctly at page borders.
     */
    public static function splitHtmlResponsePages(
        string $html,
        int $linesPerPage = 15,
        int $characterLimit = 7000
    ): array {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($html));
        if ($normalized === '') {
            return [];
        }

        $pages = [];
        foreach (array_chunk(explode("\n", $normalized), max(1, $linesPerPage)) as $lines) {
            $page = implode("\n", $lines);
            foreach (self::splitTelegramHtmlMessage($page, $characterLimit) as $part) {
                if (trim($part) !== '') {
                    $pages[] = $part;
                }
            }
        }

        return $pages;
    }

    /**
     * Rich Message's HTML parser treats ordinary source newlines as whitespace.
     * Convert meaningful line boundaries to <br> while leaving semantic block
     * boundaries and preformatted content untouched.
     */
    public static function preserveHtmlLineBreaksForRichMessage(string $html): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $html);
        if (!str_contains($normalized, "\n")) {
            return $normalized;
        }

        $preformatted = [];
        $normalized = preg_replace_callback(
            '/<pre\b[^>]*>.*?<\/pre>/is',
            static function (array $match) use (&$preformatted): string {
                $token = "\x1A" . count($preformatted) . "\x1A";
                $preformatted[$token] = $match[0];
                return $token;
            },
            $normalized
        ) ?? $normalized;

        $blockTags = '(?:p|div|ul|ol|li|table|thead|tbody|tfoot|tr|td|th|h[1-6]|blockquote|details|summary|footer|aside|hr)';
        $lines = explode("\n", $normalized);
        $result = array_shift($lines) ?? '';

        foreach ($lines as $line) {
            $left = trim($result);
            $right = ltrim($line);
            $endsWithBlock = preg_match('/<\/' . $blockTags . '>\s*$/i', $left) === 1
                || preg_match('/<hr\b[^>]*\/?>\s*$/i', $left) === 1;
            $startsWithBlock = preg_match('/<\/?' . $blockTags . '\b/i', $right) === 1;
            $result .= ($endsWithBlock || $startsWithBlock) ? "\n" : '<br>';
            $result .= $line;
        }

        return strtr($result, $preformatted);
    }


    public static function flattenRichMessage(array $richMessage): string
    {
        $texts = [];

        $nodes = (!empty($richMessage['blocks']) && is_array($richMessage['blocks']))
            ? $richMessage['blocks']
            : [$richMessage];

        foreach ($nodes as $node) {
            self::collectRichMessageText($node, $texts);
        }

        $texts = array_values(array_filter(array_map(
            static fn($text) => trim((string)$text),
            $texts
        ), static fn($text) => $text !== ''));

        return implode("\n", $texts);
    }

    /** Decode only typed Telegram service records, never user-authored JSON/text. */
    public static function membershipEvent(string $message, ?string $type): ?array
    {
        if (!in_array($type, ['new_chat_members', 'new_chat_member', 'new_chat_participant', 'left_chat_member'], true)) return null;
        $data = json_decode($message, true);
        if (!is_array($data)) return null;
        if (!array_is_list($data)) $data = [$data];
        $members = [];
        foreach ($data as $user) {
            if (!is_array($user) || !isset($user['id']) || !preg_match('/^[1-9][0-9]*$/D', (string)$user['id'])) continue;
            $members[(string)$user['id']] = ['user_id' => (string)$user['id'],
                'username' => is_string($user['username'] ?? null) ? mb_substr($user['username'], 0, 64) : null,
                'name' => mb_substr(trim((string)($user['first_name'] ?? '') . ' ' . (string)($user['last_name'] ?? '')), 0, 256)];
        }
        if (!$members) return null;
        return ['kind' => $type === 'left_chat_member' ? 'member_left' : 'members_joined',
            'subjects' => array_values($members), 'evidence' => 'telegram_service_message',
            'meaning' => 'Subjects joined/left at this message date. Message author is the actor, not necessarily a subject. A recorded join may be a rejoin, not first-ever membership.'];
    }

    public static function getPlainMessageText(string $message, ?string $type = null): string
    {
        $event = self::membershipEvent($message, $type);
        if ($event !== null) {
            return 'Telegram service event: ' . $event['kind'] . '; subjects: ' .
                implode(', ', array_map(static fn($u) => $u['name'] . ($u['username'] ? ' @' . $u['username'] : '') . ' [user_id=' . $u['user_id'] . ']', $event['subjects']));
        }
        if ($type === 'rich_message') {
            $decoded = json_decode($message, true);
            if (is_array($decoded)) {
                return self::flattenRichMessage($decoded);
            }
        }
        return self::extractStoredText($message);
    }

    /**
     * Return the value used to decide whether consecutive messages form a
     * combo. Media must be compared by Telegram file ID rather than caption:
     * otherwise every uncaptioned upload has the same empty text.
     */
    public static function getComboMessageKey(string $message, ?string $type = null): string
    {
        $mediaTypes = [
            'animation', 'photo', 'audio', 'voice', 'video',
            'video_note', 'sticker', 'document',
        ];

        if (in_array($type, $mediaTypes, true)) {
            $fileId = self::extractStoredFileId($message);
            return $fileId !== null ? $type . ':file:' . $fileId : $type . ':empty';
        }

        return self::getPlainMessageText($message, $type);
    }

    private static function collectRichMessageText(mixed $node, array &$texts): void
    {
        if (is_string($node)) {
            $texts[] = $node;
            return;
        }

        if (!is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            if (in_array($key, ['text', 'markdown', 'html'], true) && is_string($value)) {
                $texts[] = $key === 'html'
                    ? trim(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')))
                    : $value;
                continue;
            }

            if (is_array($value)) {
                self::collectRichMessageText($value, $texts);
            } elseif (is_int($key) && is_string($value)) {
                self::collectRichMessageText($value, $texts);
            }
        }
    }

    /**
     * Convert incoming text or caption and its entities into a plain string.
     * Extracts hidden URLs (text_link) and appends them to the text so they
     * can be counted by existing URL matchers.
     */
    public static function extractTextWithLinks(array $message): string
    {
        $text = (string)($message['text'] ?? $message['caption'] ?? '');
        $entities = $message['entities'] ?? $message['caption_entities'] ?? [];
        if (!is_array($entities) || $entities === []) {
            return $text;
        }
        $hiddenUrls = [];
        foreach ($entities as $entity) {
            if (($entity['type'] ?? '') === 'text_link' && !empty($entity['url'])) {
                $url = (string)$entity['url'];
                if (!str_contains($text, $url)) {
                    $hiddenUrls[] = $url;
                }
            }
        }
        if ($hiddenUrls !== []) {
            $text .= "\n" . implode("\n", array_unique($hiddenUrls));
        }
        return $text;
    }

    /**
     * Store a media file ID together with its normalized caption without a
     * database migration. Consumers must use extractStoredFileId/Text().
     */
    public static function buildStoredMediaMessage(string $fileId, array $message): string
    {
        if ($fileId === '') {
            return '';
        }

        $storedMedia = [];
        foreach (['photo', 'sticker', 'animation', 'video', 'video_note', 'audio', 'voice', 'document'] as $field) {
            if (!is_array($message[$field] ?? null)) { continue; }
            $part = $field === 'photo' ? end($message[$field]) : $message[$field];
            if (!is_array($part)) { continue; }
            $part = array_intersect_key($part, array_flip(['file_id', 'file_size', 'file_name', 'mime_type', 'duration', 'is_video', 'is_animated']));
            $storedMedia[$field] = $field === 'photo' ? [$part] : $part;
        }
        return (string)json_encode([
            '_format' => self::TELEGRAM_MESSAGE_FORMAT,
            'file_id' => $fileId,
            'text' => self::extractTextWithLinks($message),
            'media' => $storedMedia,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Extract the stored file_id from a legacy string or a V1 JSON envelope.
     */
    public static function extractStoredFileId(string $storedMessage): ?string
    {
        $decoded = self::decodeStoredMediaMessage($storedMessage);
        if ($decoded !== null) {
            return isset($decoded['file_id']) && is_string($decoded['file_id']) && $decoded['file_id'] !== ''
                ? $decoded['file_id']
                : null;
        }
        return $storedMessage !== '' ? $storedMessage : null;
    }

    /**
     * Extract the stored text from a legacy string or a V1 JSON envelope.
     */
    public static function extractStoredText(string $storedMessage): string
    {
        return self::extractStoredMediaCaption($storedMessage) ?? $storedMessage;
    }

    /** A legacy media record is a bare file ID, not a caption. */
    public static function extractStoredMediaCaption(string $storedMessage): ?string
    {
        $decoded = self::decodeStoredMediaMessage($storedMessage);
        if ($decoded !== null) {
            return isset($decoded['text']) && is_string($decoded['text']) ? $decoded['text'] : '';
        }
        return null;
    }

    private static function decodeStoredMediaMessage(string $storedMessage): ?array
    {
        if ($storedMessage === '' || $storedMessage[0] !== '{') {
            return null;
        }

        $decoded = json_decode($storedMessage, true);
        if (!is_array($decoded) || ($decoded['_format'] ?? null) !== self::TELEGRAM_MESSAGE_FORMAT) {
            return null;
        }

        return $decoded;
    }
}
