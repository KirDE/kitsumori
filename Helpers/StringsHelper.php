<?php

namespace kirde\KobametalBot\Helpers;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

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
        $html = self::sanitizeTelegramHtml($html);
        $parts = [];
        $openTags = [];

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true); // подавляем ошибки парсера
        $dom->loadHTML(mb_convert_encoding('<div>' . $html . '</div>', 'HTML-ENTITIES', 'UTF-8'));
        libxml_clear_errors();

        $walker = function ($node) use (&$walker, &$parts, &$openTags, $limit) {
            static $current = '';

            if ($node instanceof \DOMText) {
                $text = $node->nodeValue;
                while (mb_strlen($current . $text, 'UTF-8') > $limit) {
                    $remaining = $limit - mb_strlen($current, 'UTF-8');
                    $chunk = mb_substr($text, 0, $remaining, 'UTF-8');
                    $text = mb_substr($text, $remaining, null, 'UTF-8');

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

            if ($node->parentNode === null && trim($current)) {
                $parts[] = $current;
            }
        };

        $body = $dom->getElementsByTagName('div')->item(0);
        foreach ($body->childNodes as $child) {
            $walker($child);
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

        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML(mb_convert_encoding("<div>$html</div>", 'HTML-ENTITIES', 'UTF-8'), LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors();

        $body = $dom->getElementsByTagName('div')->item(0);
        if (!$body) return strip_tags($html);

        $sanitizeNode = function (DOMNode $node) use (&$sanitizeNode, $allowedTags) {
            foreach (iterator_to_array($node->childNodes) as $child) {
                if ($child instanceof DOMElement) {
                    $tag = $child->tagName;

                    if (!array_key_exists($tag, $allowedTags)) {
                        self::replaceWithChildren($child);
                        continue;
                    }

                    // Удаляем все неразрешённые атрибуты
                    foreach (iterator_to_array($child->attributes) as $attr) {
                        if (!in_array($attr->name, $allowedTags[$tag])) {
                            $child->removeAttribute($attr->name);
                        }
                    }

                    // Для <span> разрешён только class="tg-spoiler"
                    if ($tag === 'span' && $child->getAttribute('class') !== 'tg-spoiler') {
                        self::replaceWithChildren($child);
                        continue;
                    }

                    $sanitizeNode($child);
                }
            }
        };

        $sanitizeNode($body);

        $clean = '';
        foreach ($body->childNodes as $child) {
            $html = $dom->saveHTML($child);
            if ($html !== false) {
                $clean .= $html;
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