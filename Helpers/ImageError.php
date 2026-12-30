<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;
require_once __DIR__.'/EconomyFormatter.php';

/** Shared failure contract for image generation/editing. Never surface raw provider payloads. */
final class ImageError
{
    public static function classify(mixed $response): string
    {
        $error = is_array($response) ? ($response['error'] ?? '') : $response;
        if ($error instanceof \Throwable) { $error = $error->getMessage(); }
        $text = is_array($error) ? json_encode($error) : (is_scalar($error) ? (string)$error : '');
        $text .= is_array($response) ? ' '.(string)($response['error_code'] ?? '').' '.(string)($response['error_type'] ?? '') : '';
        if (preg_match('/safety[_ -]?(?:system|violations|filter)|content[_ -]?policy|content_filter|responsibleaipolicy|data[_ -]?inspection|prohibited[_ -]?content|\b(?:blocked|rejected).*safety|фильтр.*безопас/iu', $text)) return 'safety';
        if (preg_match('/quota|credits.*depleted|billing|insufficient_quota|RESOURCE_EXHAUSTED|prepayment/iu', $text)) return 'quota';
        if (preg_match('/invalid.*(?:api.?key|authentication)|unauthori[sz]ed|permission_denied|incorrect.*key/iu', $text)) return 'authentication';
        if (preg_match('/rate.?limit|too many requests/iu', $text)) return 'rate_limit';
        if (preg_match('/timeout|timed out|connection|CURL|recv failure|could not resolve/iu', $text)) return 'transport';
        if (preg_match('/overloaded|internal.*error|service.?unavailable|HTTP 50[0-9]/iu', $text)) return 'temporary';
        if (preg_match('/invalid.*(?:image|format|request)|unsupported.*(?:image|format)|image.*(?:large|size)|corrupted/iu', $text)) return 'input';
        return 'provider';
    }

    public static function notice(object $bot, mixed $response, string $provider): string
    {
        $category = self::classify($response);
        $reason = '';
        // Only an allowlisted category from the service, never its echoed prompt or URLs.
        $error = is_array($response) ? ($response['error'] ?? '') : $response;
        $text = is_array($error) ? json_encode($error) : (is_string($error) ? $error : '');
        if ($category === 'safety' && preg_match('/safety_violations=\[abuse\]/i', $text)) $reason = ' (abuse)';
        $label = ['chatgpt'=>'OpenAI','gemini'=>'Google Gemini','qwen'=>'Qwen'][$provider] ?? 'AI';
        return (new EconomyFormatter($bot))->text('images.error_'.$category, ['provider'=>$label,'reason'=>$reason]);
    }

    public static function log(object $bot, mixed $response, string $provider): void
    {
        $category = self::classify($response);
        $http = is_array($response) ? (int)($response['http_status'] ?? 0) : 0;
        $bot->log('image_provider_failure provider='.preg_replace('/[^a-z]/','',$provider).' category='.$category.' http='.$http);
    }
}
