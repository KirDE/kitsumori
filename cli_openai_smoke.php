<?php

declare(strict_types=1);
require_once __DIR__.'/Helpers/RuntimeConfig.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/vendor/autoload.php';

use kirde\KobametalBot\ChatGPT;

$config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
$apiKey = trim((string)($config['chatGptApiKey'] ?? ''));
if ($apiKey === '') {
    fwrite(STDERR, "openai_api_key=missing\n");
    exit(1);
}

new ChatGPT();

$structured = ChatGPT::queryStructured(
    'Return OK and no memory change.',
    'Follow the supplied schema.',
    [
        'type' => 'object',
        'properties' => [
            'reply' => ['type' => 'string'],
            'memory_action' => ['type' => 'string', 'enum' => ['none']],
            'memory' => ['type' => 'string'],
        ],
        'required' => ['reply', 'memory_action', 'memory'],
        'additionalProperties' => false,
    ],
    'engine_deploy_smoke'
);
if (!empty($structured['error']) || trim((string)($structured['reply'] ?? '')) === '') {
    fwrite(STDERR, "text_model=failed\n");
    exit(1);
}
echo 'text_model=' . ChatGPT::CURRENT_MODEL . " status=available\n";

$fixture=imagecreatetruecolor(32,32);
imagefill($fixture,0,0,imagecolorallocate($fixture,240,240,240));
ob_start();imagepng($fixture);$fixtureBytes=ob_get_clean();imagedestroy($fixture);
$luna = ChatGPT::uploadMediaStructured(
    $fixtureBytes,'image/png','luna-smoke.png',
    'Inspect this synthetic test image. Return OK and no memory change.', 'Follow the supplied schema. No web search.',
    ['type'=>'object','properties'=>['reply'=>['type'=>'string'],'memory_action'=>['type'=>'string','enum'=>['none']],
        'memory'=>['type'=>'string']],'required'=>['reply','memory_action','memory'],'additionalProperties'=>false],
    'engine_luna_deploy_smoke', ChatGPT::LUNA_MODEL
);
if (!empty($luna['error']) || trim((string)($luna['reply']??''))==='') {
    fwrite(STDERR,"luna_model=failed\n");exit(1);
}
echo 'luna_model=' . ChatGPT::LUNA_MODEL . " status=available visual_analysis=available\n";

$imageModel = rawurlencode(ChatGPT::CURRENT_IMAGE_MODEL);
$ch = curl_init('https://api.openai.com/v1/models/' . $imageModel);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey],
    CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
]);
$response = curl_exec($ch);
$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = $response === false ? curl_error($ch) : '';
curl_close($ch);

$decoded = is_string($response) ? json_decode($response, true) : null;
if ($status !== 200 || !is_array($decoded) || ($decoded['id'] ?? '') !== ChatGPT::CURRENT_IMAGE_MODEL) {
    fwrite(STDERR, 'image_model=failed http_status=' . $status . ($error !== '' ? ' transport_error=1' : '') . "\n");
    exit(1);
}
echo 'image_model=' . ChatGPT::CURRENT_IMAGE_MODEL . " status=available\n";

// Check access without generating audio on every deployment.
$audioModel = rawurlencode(ChatGPT::AUDIO_ANALYSIS_MODEL);
$ch = curl_init('https://api.openai.com/v1/models/' . $audioModel);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey],
    CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
]);
$response = curl_exec($ch);
$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = $response === false ? curl_error($ch) : '';
curl_close($ch);
$decoded = is_string($response) ? json_decode($response, true) : null;
if ($status !== 200 || !is_array($decoded) || ($decoded['id'] ?? '') !== ChatGPT::AUDIO_ANALYSIS_MODEL) {
    fwrite(STDERR, 'audio_model=failed http_status=' . $status . ($error !== '' ? ' transport_error=1' : '') . "\n");
    exit(1);
}
echo 'audio_model=' . ChatGPT::AUDIO_ANALYSIS_MODEL . " status=available\n";
