<?php

namespace kirde\KobametalBot\Helpers;

use DOMDocument;
use DOMElement;
use DOMNode;
use League\CommonMark\GithubFlavoredMarkdownConverter;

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

    /**
     * Keeps only markup that Telegram supports. Entities are never decoded
     * before parsing: callers escape user-supplied names and titles with
     * them, and decoding would turn that text back into live markup.
     */
    public static function sanitizeTelegramHtml($html): string
    {
        $html = (string)$html;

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

        // Special case for unclosed tags
        if (preg_match('/<([a-z]+)[^>]*>(?!.*<\/\1>)/i', $html, $matches)) {
            $tag = $matches[1];
            if (in_array(strtolower($tag), array_keys($allowedTags))) {
                $html .= "</{$tag}>";
            }
        }

        // Special case for text with < character
        if (strpos($html, '<') !== false && strpos($html, '</') === false && strpos($html, '/>') === false) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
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
            $clean = trim($clean);
            if (str_starts_with($clean, '<p>') && str_ends_with($clean, '</p>')) {
                $clean = substr($clean, 3, -4);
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
        if ($limit < 1) {
            throw new \InvalidArgumentException('Markdown chunk limit must be positive');
        }
        // Very small chunks have no room for balanced fences and content.
        if ($limit < 32) {
            return mb_str_split($text, $limit, 'UTF-8');
        }
        $workingLimit = $limit - 4;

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
                $language = self::fenceLanguage((string)end($languages));
                // Reopen with less than the minimum consumed length, even at small limits.
                if (strlen($language) + 4 >= $minimumBreak) {
                    $language = '';
                }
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

    private static function fenceLanguage(string $info): string
    {
        $info = trim($info);
        return preg_match('/^[\w+-]{0,30}$/D', $info) ? $info : '';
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
                    ? self::fenceLanguage($match[1])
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
        if ($converter !== null) {
            return $converter;
        }
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        $spoilers = new TelegramSpoilerProcessor();
        $converter->getEnvironment()->addInlineParser($spoilers);
        $converter->getEnvironment()->addDelimiterProcessor($spoilers);
        $converter->getEnvironment()->addRenderer(TelegramSpoiler::class, $spoilers);
        return $converter;
    }

    /** Render CommonMark into the ordinary Bot API's smaller HTML subset. */
    public static function ordinaryMarkdownToHtml(string $markdown): string
    {
        return self::ordinaryHtml(self::markdownToHtml($markdown));
    }

    public static function ordinaryHtml(string $html): string
    {
        $doc=new \DOMDocument('1.0','UTF-8');$old=libxml_use_internal_errors(true);
        try{$doc->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>',LIBXML_NONET|LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);}
        finally{libxml_clear_errors();libxml_use_internal_errors($old);}
        $render = static function (DOMNode $node, ?int $number = null, bool $inSpoiler = false, bool $inLink = false) use (&$render): string {
            if($node instanceof \DOMText)return htmlspecialchars($node->textContent,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            if(!$node instanceof \DOMElement){$out='';foreach($node->childNodes as $child)$out.=$render($child);return $out;}
            $tag = strtolower($node->tagName);
            if ($tag === 'tr') {
                // Ignore CommonMark's indentation between cells, not empty cells.
                $cells = [];
                foreach ($node->childNodes as $cell) {
                    if (in_array($cell->nodeName, ['td', 'th'], true)) {
                        $cells[] = $render($cell, null, $inSpoiler, $inLink);
                    }
                }
                return implode(' | ', $cells) . "\n";
            }
            $tableSection = in_array($tag, ['table', 'thead', 'tbody', 'tfoot'], true);
            $body = '';
            $next = $tag === 'ol' ? (int)($node->getAttribute('start') ?: 1) : null;
            foreach ($node->childNodes as $child) {
                if ($tableSection && $child instanceof \DOMText && trim($child->textContent) === '') { continue; }
                $ordered = $next !== null && $child->nodeName === 'li';
                $body .= $render($child, $ordered ? $next++ : null, $inSpoiler || $tag === 'tg-spoiler', $inLink || $tag === 'a');
            }
            // Ordinary Telegram entities cannot combine code/pre with a
            // spoiler or link. Keep the escaped content and outer entity.
            if (($inSpoiler || $inLink) && ($tag === 'code' || $tag === 'pre')) { return $body; }
            if ($tag === 'tg-spoiler' && $inSpoiler) { return $body; }
            if ($tag === 'blockquote' && preg_match('~<(?:a|blockquote|pre|code)\b~i', $body)) { return $body . "\n"; }
            if(in_array($tag,['strong','b'],true))return '<b>'.$body.'</b>';
            if(in_array($tag,['em','i'],true))return '<i>'.$body.'</i>';
            if(in_array($tag,['del','s'],true))return '<s>'.$body.'</s>';
            if(in_array($tag,['code','pre','blockquote','tg-spoiler'],true))return '<'.$tag.'>'.$body.'</'.$tag.'>';
            if ($tag === 'a' || $tag === 'img') {
                $href = $node->getAttribute($tag === 'img' ? 'src' : 'href');
                $safe = preg_match('~^(?:https?://|tg://)~i', $href);
                $url = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if ($tag === 'img') {
                    $body = htmlspecialchars($node->getAttribute('alt'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    if ($body === '' && $safe) { $body = $url; }
                }
                if ($inLink) { return $body; }
                return $safe ? '<a href="' . $url . '">' . $body . '</a>' : $body;
            }
            if($tag==='br')return "\n";
            if($tag==='li')return ($number === null ? '• ' : $number . '. ') . ltrim($body)."\n";
            if(preg_match('/^h[1-6]$/D',$tag))return '<b>'.$body.'</b>'."\n";
            if(in_array($tag,['p','div','ul','ol'],true))return $body."\n";
            return $body;
        };
        return trim($render($doc));
    }

    /** Pack final HTML, counting escaped text, line breaks and closing tags.
     * Reopen complete tags (including href) across transport boundaries. */
    public static function splitRenderedHtml(string $html, int $limit): array
    {
        if (mb_strlen($html, 'UTF-8') <= $limit) {
            return [$html];
        }
        $parts = [];
        $current = $prefix = $suffix = '';
        $room = $limit;
        $flush = static function () use (&$parts, &$current, &$prefix, &$suffix, &$room, $limit): void {
            // A separator or newly opened wrapper alone is not a message.
            // Media and dividers can carry content without a text node.
            if ($current !== $prefix && (trim(strip_tags($current)) !== ''
                || preg_match('/<(?:img|audio|video|hr|tg-math|tg-emoji)\b/i', $current))) {
                $parts[] = $current . $suffix;
            }
            $current = $prefix;
            $room = $limit - mb_strlen($prefix . $suffix, 'UTF-8');
        };
        $append = static function (string $token) use (&$current, &$room, $flush): void {
            $size = mb_strlen($token, 'UTF-8');
            if ($size > $room) {
                $flush();
            }
            $current .= $token;
            $room -= $size;
        };
        $walk = static function (DOMNode $node) use (&$walk, &$prefix, &$suffix, &$room, &$current, $append, $flush, $limit): void {
            if ($node instanceof \DOMText) {
                $capacity = $limit - mb_strlen($prefix . $suffix, 'UTF-8');
                // Keep URLs, mentions and commands together if they fit in a
                // fresh part. Only split a token that cannot fit on its own.
                foreach (preg_split('/(\s+)/u', $node->nodeValue, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $token) {
                    $escaped = htmlspecialchars($token, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    if (mb_strlen($escaped, 'UTF-8') <= $capacity) {
                        $append($escaped);
                        continue;
                    }
                    foreach (mb_str_split($token, 1, 'UTF-8') as $char) {
                        $append(htmlspecialchars($char, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                    }
                }
                return;
            }
            if (!$node instanceof DOMElement) {
                return;
            }
            $tag = $node->tagName;
            if (in_array($tag, ['br', 'hr'], true)) {
                $append("<$tag>");
                return;
            }
            $capacity = $limit - mb_strlen($prefix . $suffix, 'UTF-8');
            // Keep a table intact when possible, otherwise pack complete rows.
            // As with list items, split a row only if it cannot fit on its own.
            if (in_array($tag, ['li', 'tg-spoiler', 'a', 'table', 'tr'], true)) {
                $whole = $node->ownerDocument->saveHTML($node);
                if (mb_strlen($whole, 'UTF-8') <= $capacity) {
                    $append($whole);
                    return;
                }
                if ($tag === 'table') { $flush(); }
            }
            $open = '<' . $tag;
            foreach ($node->attributes as $attr) {
                $open .= ' ' . $attr->name . '="' . htmlspecialchars($attr->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
            $open .= '>';
            $close = "</$tag>";
            $cost = mb_strlen($open . $close, 'UTF-8');
            // Prefer a hidden answer over an oversized enclosing link.
            $reserve = 6 + ($node->getElementsByTagName('tg-spoiler')->length ? strlen('<tg-spoiler></tg-spoiler>') : 0);
            // Do not replicate huge attributes (URLs, code language names, etc.)
            // across messages. Keep semantic tags such as code without their hints.
            if ($node->hasAttributes() && $cost > $capacity / 2 && $tag !== 'a') {
                $open = "<$tag>";
                $cost = strlen($open . $close);
            }
            if ($cost + $reserve > $capacity || $cost > $capacity / 2) {
                foreach ($node->childNodes as $child) { $walk($child); }
                return;
            }
            if ($cost + $reserve > $room) { $flush(); }
            $room -= $cost;
            $current .= $open;
            $parentPrefix = $prefix;
            $parentSuffix = $suffix;
            $prefix .= $open;
            $suffix = $close . $suffix;
            $ordinal = (int)($node->getAttribute('start') ?: 1);
            foreach ($node->childNodes as $child) {
                // Whitespace between list items is not content. It must not flush
                // a full list before the next item's ordinal is available.
                if ($child instanceof \DOMText && trim($child->nodeValue) === ''
                    && in_array($tag, ['ol', 'ul', 'table', 'thead', 'tbody', 'tfoot', 'tr'], true)) {
                    continue;
                }
                if ($tag === 'ol' && $child->nodeName === 'li') {
                    // Only the prefix for future parts changes, never the active list.
                    $prefix = $parentPrefix . '<ol start="' . $ordinal++ . '">';
                }
                $walk($child);
            }
            $current .= $close;
            $prefix = $parentPrefix;
            $suffix = $parentSuffix;
        };
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        foreach ($doc->getElementsByTagName('div')->item(0)->childNodes as $child) { $walk($child); }
        $flush();
        return $parts;
    }

    /**
     * Estimate the height of compact, rendered CommonMark replies. Leave
     * larger articles to Telegram and return a byte offset into the original HTML.
     */
    public static function replyPreviewOffset(string $html): ?int
    {
        if (!str_starts_with($html, '<p>') || str_contains($html, '<details')) {
            return null;
        }
        // Count one line per block or explicit break. In a loose list the
        // first paragraph shares its line with the item marker. Source
        // newlines between tags are only indentation after break conversion.
        $visualLines = preg_match_all('~<li>\s*<p>|<(?:p|li|tr|h[1-6]|br)(?=[\s/>])~i', $html);
        if ($visualLines < 40
            || mb_strlen(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8') > 6000) {
            return null;
        }
        // The first complete top-level paragraph is the lead. Do not cut
        // inside a link, spoiler, table, list, or preformatted block.
        $end = strpos($html, '</p>');
        if ($end === false) { return null; }
        $lead = substr($html, 0, $end + 4);
        $text = trim(html_entity_decode(strip_tags($lead), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($text === '' || mb_strlen($text, 'UTF-8') > 350 || preg_match_all('~<br\s*/?>~i', $lead) > 3) {
            return null;
        }
        return strlen($lead);
    }

    public static function shouldUseLongRichTransport(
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
        $previousLine = $result;

        foreach ($lines as $line) {
            $left = trim($previousLine);
            $previousLine = $line;
            $right = ltrim($line);
            $endsWithBlock = preg_match('/<\/' . $blockTags . '>\s*$/i', $left) === 1
                || preg_match('/<(?:hr|br)\b[^>]*\/?>\s*$/i', $left) === 1;
            $startsWithBlock = preg_match('/^<\/?' . $blockTags . '\b/i', $right) === 1;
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
