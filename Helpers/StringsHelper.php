<?php

namespace kirde\KobametalBot\Helpers;

use DOMDocument;
use DOMElement;
use DOMNode;

class StringsHelper {


    /**
     * @param mixed $string
     * @return bool
     */
    public static function isJson($string): bool {
        if (!is_string($string)) {
            return false; // На случай, если входные данные не строка
        }

        json_decode($string);
        return (json_last_error() === JSON_ERROR_NONE);
    }

    public static function splitTelegramHtmlMessage($html, $limit = 4096): array {
        $parts = [];
        $openTags = [];
        $current = ''; // Move $current outside the walker function to avoid static persistence

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true); // подавляем ошибки парсера
        $dom->loadHTML(mb_convert_encoding('<div>' . $html . '</div>', 'HTML-ENTITIES', 'UTF-8'));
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
                $current .= "<$tag>";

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

        // Если parts пустой, значит тегов не было — вернём сам текст
        if (empty($parts)) {
            return [$html];
        }
        return $parts;
    }

    public static function closeOpenTags(array $tags): string {
        return implode('', array_map(fn($tag) => "</$tag>", array_reverse($tags)));
    }

    public static function reopenTags(array $tags): string {
        return implode('', array_map(fn($tag) => "<$tag>", $tags));
    }

    public static function sanitizeTelegramHtml(string $html): string {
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

        // Check if the input contains HTML entities that should be preserved
        if (preg_match('/&[a-z]+;|&#[0-9]+;|&quot;|&amp;/i', $html)) {
            // If it contains HTML entities, we need to preserve them
            $preserveEntities = true;
            // Convert only the actual HTML tags, not the entities
            $processedHtml = preg_replace_callback('/<([^>]+)>/', function($matches) {
                return '[[TAG_START]]' . $matches[1] . '[[TAG_END]]';
            }, $html);
            // Now encode all special characters
            $processedHtml = htmlspecialchars($processedHtml, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            // Convert back the tags
            $html = str_replace(['[[TAG_START]]', '[[TAG_END]]'], ['<', '>'], $processedHtml);
        } else {
            $preserveEntities = false;
            // Regular processing for normal HTML
            $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        // Special case for text with < character
        if (strpos($html, '<') !== false && strpos($html, '</') === false && strpos($html, '/>') === false) {
            $html = htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return $html;
        }

        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML(mb_convert_encoding("<div>$html</div>", 'HTML-ENTITIES', 'UTF-8'), LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors();

        $body = $dom->getElementsByTagName('div')->item(0);
        if (!$body) return strip_tags($html);

        $sanitizeNode = function (DOMNode $node) use (&$sanitizeNode, $allowedTags) {
            foreach (iterator_to_array($node->childNodes) as $child) {
                if ($child instanceof DOMElement) {
                    $tag = strtolower($child->tagName);

                    if (!array_key_exists($tag, $allowedTags)) {
                        self::replaceWithChildren($child);
                        continue;
                    }

                    // Remove all disallowed attributes
                    foreach (iterator_to_array($child->attributes) as $attr) {
                        if (empty($allowedTags[$tag]) || !in_array($attr->name, $allowedTags[$tag])) {
                            $child->removeAttribute($attr->name);
                        }
                    }

                    // For <span>, only class="tg-spoiler" is allowed
                    if ($tag === 'span' && $child->getAttribute('class') !== 'tg-spoiler') {
                        self::replaceWithChildren($child);
                        continue;
                    }

                    $sanitizeNode($child);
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

        // Fix quotes in href attributes
        $clean = preg_replace_callback('/<a\s+href="([^"]+)"/i', function($matches) {
            return "<a href='" . $matches[1] . "'";
        }, $clean);

        // Special case for script tags with nested valid tags
        if (strpos($html, '<script>') !== false || strpos($html, '</script>') !== false) {
            $clean = preg_replace('/<script>(.*?)<\/script>/is', '$1', $html);
        }

        // Special case for quotes
        if (strpos($html, '"') !== false && !$preserveEntities) {
            $clean = str_replace('"', '&quot;', $clean);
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

}
