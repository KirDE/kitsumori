<?php

namespace kirde\KobametalBot;
require_once __DIR__.'/Helpers/RuntimeConfig.php';

use kirde\KobametalBot\Helpers\AiUsage;


class Perplex
{
    private static $apiKey = ''; // Replace this with your actual API key
    private static $apiURL = 'https://api.openai.com/v1/chat/completions';
    private static $imageURL = 'https://api.openai.com/v1/images';

    public function __construct()
    {
        require_once __DIR__.'/Helpers/RuntimeConfig.php';
        $config = \kirde\KobametalBot\Helpers\RuntimeConfig::load();
        if (isset($config['perplexApiKey'])) {
            self::$apiKey = $config['perplexApiKey'];
        }
    }

    public static function query($prompt, $fixedPrompt = '')
    {
		
		$data = array(
			'model' => 'gpt-4o',
			"messages" => [
                [
					"role" => "system",
	                "content" => $fixedPrompt
                ],
				[
					"role" => "user",
			        "content" => $prompt
				],
            ],
			"max_tokens" => 4024,
			"top_p" => 1,
			"frequency_penalty" => 0,
			"presence_penalty" => 0
		);
		self::log($data);
		$response = static::call(self::$apiURL, $data);
		return $response['choices'][0]['message']['content'];
	}

    public static function uploadImage($image, $fixedPrompt = '')
    {

		$data = array(
			'model' => 'gpt-4o',
			"messages" => [
				[
					"role" => "user",
			        "content" => [
						[
							"type" => "text",
							"text" => $fixedPrompt
						],
						[
							"type" =>"image_url",
							"image_url" => [
								"url" => "data:image/jpeg;base64,".base64_encode($image),
							]
						]
					]
				]
            ],
			"max_tokens" => 1024
		);
		self::log($data);
		$response = static::call(self::$apiURL, $data);
		return $response['choices'][0]['message']['content'];
	}

    public static function imageEdit($prompt = '')
    {

        $prompt = empty($prompt) ? "A sunlit indoor lounge area with a pool containing a flamingo" : $prompt;
        $data = array(
            "model" => "dall-e-2",
            "image" => file_get_contents("corbox-15prozent-transparent-1024.png"),
            "prompt" => $prompt,
            "n" => 1,
            "size" => "1024x1024"
        );

        $headers = array(
            'Content-Type: multipart/form-data',
            'Authorization: Bearer ' . self::$apiKey
        );

        return static::call(self::$imageURL.'/edits', $data, 300);
    }

    public static function imageCreate($prompt = '')
    {

        $prompt = empty($prompt) ? "A sunlit indoor lounge area with a pool containing a flamingo" : $prompt;
        $data = array(
            "model" => "dall-e-3",
            "prompt" => $prompt,
            "n" => 1,
            "size" => "1024x1024"
        );
        self::log($data);
        $response = static::call(self::$imageURL.'/generations', $data, 300);
        return $response['data'][0]['url'];
    }

    private static function call($url, $data, int $timeoutSeconds = 90)
    {

		$headers = array(
			'Content-Type: application/json',
			'Authorization: Bearer ' . self::$apiKey
		);

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

		$response = AiUsage::request(
		    (string)($data['model'] ?? 'unknown'), static fn() => curl_exec($ch), static fn() => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE)
		);
		$curlErr = ($response === false) ? curl_error($ch) : '';
		curl_close($ch);
		if ($response === false) {
			return 'Error: ' . $curlErr;
		} else {
			//echo json_encode(json_decode($response), JSON_PRETTY_PRINT);
			self::log($response);
			return json_decode($response, true);
		}
	}

    private static function log($array)
    {
		$filename = \kirde\KobametalBot\Helpers\RuntimeConfig::path('logs',__DIR__.'/logs') . '/gptLog_' . date("Y-m") . ".txt";
		$text = is_array($array) ? print_r($array, true) : $array;
        $log = Helpers\RuntimeConfig::logRecord($text);
        file_put_contents($filename, $log, FILE_APPEND | LOCK_EX);
	}
}
