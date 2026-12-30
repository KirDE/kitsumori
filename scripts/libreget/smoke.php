<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__, 2).'/Helpers/LibreGet.php';

use kirde\KobametalBot\Helpers\LibreGet;

// One authorized URL per line. No registry, Telegram client, message archive or provider keys.
$count = $failures = 0;
while (($url = fgets(STDIN)) !== false) {
    if (trim($url) === '') { continue; }
    $result = ['sample'=>++$count];
    try {
        $result += LibreGet::verify(trim($url));
    } catch (RuntimeException|LengthException $error) {
        $result['error'] = $error->getMessage();
        $failures++;
    }
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
}
exit($count && !$failures ? 0 : 1);
