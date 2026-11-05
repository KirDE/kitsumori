<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Versioned deterministic fingerprints; no network, semantic-topic matching or LLM bans. */
final class SpamMatcher
{
    public const VERSION = 1;

    public static function sample(array $message): array
    {
        $text = mb_substr((string)($message['text'] ?? $message['caption'] ?? ''), 0, 10000);
        $entities = array_slice($message['entities'] ?? $message['caption_entities'] ?? [], 0, 100);
        $anchors = [];
        preg_match_all('~(?:https?://|www\.|t\.me/)[^\s<>"\x{00ab}\x{00bb}]+~iu', $text, $urls);
        foreach ($entities as $entity) {
            if (($entity['type'] ?? '') === 'text_link' && is_string($entity['url'] ?? null)) { $urls[0][] = $entity['url']; }
        }
        foreach ($urls[0] as $url) {
            $anchor = self::url($url);
            if ($anchor !== null) { $anchors[] = $anchor; }
        }
        preg_match_all('/(?<![\pL\pN_])@[a-z0-9_]{5,32}\b/iu', $text, $contacts);
        foreach ($contacts[0] as $contact) { $anchors[] = mb_strtolower($contact); }
        preg_match_all('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/iu', $text, $emails);
        foreach ($emails[0] as $email) { $anchors[] = mb_strtolower($email); }
        $anchors = array_values(array_unique($anchors)); sort($anchors);
        $media = [];
        $photo = $message['photo'] ?? [];
        if (is_array($photo) && $photo) { $last = end($photo); if (!empty($last['file_unique_id'])) { $media[] = 'photo:' . $last['file_unique_id']; } }
        foreach (['video','animation','document','audio','voice','sticker','video_note'] as $kind) {
            if (!empty($message[$kind]['file_unique_id'])) { $media[] = $kind . ':' . $message[$kind]['file_unique_id']; }
        }
        $normal = self::normalize($text);
        $tokens = preg_split('/\s+/u', $normal, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $unique = array_values(array_unique($tokens));
        $quoted = false;
        $stack=isset($message['rich_message'])?[$message['rich_message']]:[];$budget=1000;
        while($stack && $budget-->0){
            $node=array_pop($stack);if(!is_array($node)){continue;}
            if(in_array($node['type']??'', ['quote','blockquote','block_quote','expandable_blockquote'],true)){$quoted=true;break;}
            foreach($node as $value){if(is_array($value)){$stack[]=$value;}}
        }
        if($budget<=0){$quoted=true;}
        foreach ($entities as $entity) { if (in_array($entity['type'] ?? '', ['blockquote','expandable_blockquote'], true)) { $quoted = true; } }
        $quoted = $quoted || preg_match('/^\s*[>«“]/u', $text) === 1 || preg_match('/^\s*(?:[>«“]|(?:warning|beware|do not|don\x27t|avoid|report this|this is (?:spam|a scam)|это (?:спам|мошенничество)|не (?:переходите|ведитесь|открывайте)|осторожно|внимание.{0,15}мошен|cuidado|advertencia|esto es (?:spam|una estafa)|no (?:abras|abran|hagas clic)))\b/iu', $text) === 1;
        $long = mb_strlen($normal) >= 80 && count($tokens) >= 12 && count($unique) >= 8;
        // /spam is an explicit administrator decision, including for one-word text.
        // Length gates only fuzzy matching; short samples match the complete fingerprint.
        // A bare common hosting URL still is not a distinctive message/contact.
        $withoutUrls = preg_replace('~(?:https?://|www\.|t\.me/)[^\s<>"\x{00ab}\x{00bb}]+~iu', '', $text);
        $usable = !$quoted && (self::normalize($withoutUrls) !== '' || $anchors || ($media && $normal === ''));
        return ['version'=>self::VERSION,'text'=>$text,'normal'=>$normal,'tokens'=>$tokens,'anchors'=>$anchors,
            'media'=>$media,'usable'=>(bool)$usable,'fuzzy'=>(bool)$long,'quoted'=>$quoted,
            'hash'=>hash('sha256', json_encode([$normal,$anchors,$media,$quoted], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))];
    }

    private static function normalize(string $text): string
    {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        $text = preg_replace('/[\p{Cf}\x{00ad}]/u', '', $text);
        $text = mb_strtolower($text, 'UTF-8');
        return trim(preg_replace('/[^\pL\pN]+/u', ' ', $text));
    }

    private static function url(string $url): ?string
    {
        $url = rtrim($url, '.,!?:;)');
        if (!preg_match('~^https?://~i', $url)) { $url = 'https://' . $url; }
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) || empty($parts['host'])) { return null; }
        $host = strtolower($parts['host']); $path = rtrim($parts['path'] ?? '', '/');
        parse_str($parts['query'] ?? '', $query);
        foreach (array_keys($query) as $key) { if (preg_match('/^(utm_|fbclid$|gclid$)/i', $key)) { unset($query[$key]); } }
        ksort($query);
        // A hosting domain alone is never a distinctive contact fingerprint.
        return $path !== '' || $query ? $host . $path . ($query ? '?' . http_build_query($query) : '') : null;
    }

    /** Returns a reason and score only for high-specificity matches. */
    public static function match(array $rule, array $candidate, bool $fuzzy = true): ?array
    {
        if (($rule['version'] ?? 0) !== self::VERSION || empty($rule['usable']) || !empty($candidate['quoted'])) { return null; }
        if ($rule['normal'] === $candidate['normal'] && $rule['anchors'] === $candidate['anchors']
            && $rule['media'] === $candidate['media']) { return ['kind'=>'exact','score'=>1.0]; }
        if (!$fuzzy || empty($rule['fuzzy']) || empty($candidate['fuzzy']) || $rule['media'] !== $candidate['media']) { return null; }
        $a = $rule['tokens']; $b = $candidate['tokens'];
        if (min(count($a), count($b)) / max(count($a), count($b)) < 0.90) { return null; }
        $setA = array_unique($a); $setB = array_unique($b);
        $intersection = count(array_intersect($setA, $setB));
        $jaccard = $intersection / max(1, count(array_unique(array_merge($setA, $setB))));
        $grams = static function(array $tokens): array {
            $result=[]; for ($i=0;$i<count($tokens)-2;$i++) { $result[]=implode(' ',array_slice($tokens,$i,3)); }
            return array_values(array_unique($result));
        };
        $ga=$grams($a);$gb=$grams($b);
        $dice=2*count(array_intersect($ga,$gb))/max(1,count($ga)+count($gb));
        $sameContact = count(array_intersect($rule['anchors'], $candidate['anchors'])) > 0;
        // Shared contact alone is insufficient; changing contacts needs even closer text.
        $threshold = $sameContact ? 0.84 : 0.92;
        if ($jaccard < $threshold || $dice < ($sameContact ? 0.72 : 0.86)) { return null; }
        return ['kind'=>'similar','score'=>round(min($jaccard,$dice),4)];
    }
}
