<?php

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\StringsHelper;


class ChatGPT
{
    const OLD_MODEL = 'gpt-4.1';
    const CURRENT_MODEL = 'gpt-5.2';
    const MINI_MODEL = 'gpt-5-mini';
    const CURRENT_IMAGE_MODEL = 'gpt-image-1.5'; //'-2025-12-16';gpt-image-1
    const CURRENT_IMAGE_EDIT_MODEL = 'gpt-image-1';
    private static string $apiKey = '';
    private static string $apiURL = 'https://api.openai.com/v1/chat/completions';
    private static string $imageURL = 'https://api.openai.com/v1/images';

    public function __construct()
    {
        $config = include __DIR__ . '/config.php';
        if (isset($config['chatGptApiKey'])) {
            self::setApiKey($config['chatGptApiKey']);
        }
    }

    public static function setApiKey(string $apiKey)
    {
        self::$apiKey = $apiKey;
    }

    public static function query($prompt, $fixedPrompt = '', $model = self::CURRENT_MODEL)
    {
        $data = [
            'model' => $model,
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

            "temperature" => 1.0,
            "top_p" => 1,
            "frequency_penalty" => 0,
            "presence_penalty" => 0
        ];

        switch ($model) {
            case self::MINI_MODEL:
            case self::CURRENT_MODEL:
                $data['max_completion_tokens'] = 10000;
                break;
            case self::OLD_MODEL:
            default:
                $data['max_tokens'] = 10000;
                break;
        }
		self::log($data);
		$response = static::call(self::$apiURL, $data);
		return $response['choices'][0]['message']['content'];
	}

    public static function uploadImage($image, $fixedPrompt = '', $model = self::CURRENT_MODEL)
    {

		$data = [
			'model' => $model,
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
		];
		self::log($data);
		$response = static::call(self::$apiURL, $data);
		return $response['choices'][0]['message']['content'];
	}

    public static function imageEdit($image, $prompt = '')
    {
        $prompt = empty($prompt) ? "Modify this image somehow related to Babymetal" : $prompt;
        
        $tmpFile = sys_get_temp_dir() . '/' . uniqid('img_') . '.png';
        file_put_contents($tmpFile, $image);

        $data = array(
            "model" => 'chatgpt-image-latest',
            "image" => new \CURLFile($tmpFile, 'image/png', 'image.png'),
            "prompt" => $prompt,
            "response_format" => "b64_json"
        );

        $headers = array(
            'Authorization: Bearer ' . self::$apiKey
        );
        
        // Ensure we log what we send (remove the curl file so log is clean)
        $logData = $data;
        $logData['image'] = '[File Content Uploaded]';
        self::log($logData);

        $ch = curl_init(self::$imageURL.'/edits');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        curl_close($ch);
        @unlink($tmpFile);

        if ($response === false) {
            $err = curl_error($ch);
            self::log("CURL ERROR: " . $err);
            return ['error' => 'API Error: ' . $err];
        }

        if (StringsHelper::isJson($response)) {
            $responseLog = json_decode($response, true);
            if (isset($responseLog['data'][0]['b64_json'])) {
                $logCopy = $responseLog;
                $logCopy['data'][0]['b64_json'] = '[Base64 image removed]';
                self::log($logCopy);
                
                return ['data' => $responseLog['data'][0]['b64_json']];
            } else {
                self::log("API ERROR RESPONSE:");
                self::log($responseLog);
                
                $msg = !empty($responseLog['error']['message']) ? $responseLog['error']['message'] : (is_string($responseLog['error']) ? $responseLog['error'] : json_encode($responseLog['error'], JSON_UNESCAPED_SLASHES));
                return ['error' => $msg];
            }
        }
        
        // Log the raw string response if it wasn't JSON
        self::log("RAW/UNEXPECTED RESPONSE:");
        self::log($response);
        
        return ['error' => 'No image data in response'];
    }

    public static function imageCreate($prompt = ''): array
    {
        $prompt = empty($prompt) ? "Babymetal in a real life" : $prompt;
        $data = array(
            "model" => self::CURRENT_IMAGE_MODEL,
            "prompt" => $prompt,
            "moderation" => "low",
            //"quality" => "auto",
            //"size" => "auto",
        );
        self::log($data);
        $response = static::call(self::$imageURL.'/generations', $data);
        if (!empty($response['data'][0]['b64_json'])) {
            return ['data' => $response['data'][0]['b64_json']];
        } elseif (!empty($response['error'])) {
            // Return only the error message string
            $message = !empty($response['error']['message'])
                ? $response['error']['message']
                : (is_string($response['error']) ? $response['error'] : json_encode($response['error'], JSON_UNESCAPED_SLASHES));
            return ['error' => $message];
        } else {
            // Unknown error: return only message part
            return ['error' => 'No response'];
        }
    }

    private static function call($url, $data)
    {

		$headers = array(
			'Content-Type: application/json',
			'Authorization: Bearer ' . self::$apiKey
		);

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

		$response = curl_exec($ch);

		curl_close($ch);
		if ($response === false) {
			return 'Error: ' . curl_error($ch);
		} else {
			//echo json_encode(json_decode($response), JSON_PRETTY_PRINT);
            if(StringsHelper::isJson($response)) {
                $responseLog = $response = json_decode($response, true);
                if (isset($responseLog['data'][0]['b64_json'])) {
                    $responseLog['data'][0]['b64_json'] = '';
                }
                self::log(json_encode($responseLog));
                return $response;
            } else {
                self::log(json_encode($response));
                return ['error' => $response];
            }
		}
	}

    private static function log($array)
    {
		$filename = "logs/gptLog_" . date("Y-m") . ".txt";
		$text = is_array($array) ? print_r($array, true) : $array;
		$log = date("Y-m-d H:i:s") . ';' . $text . "\n";
		file_put_contents($filename, $log, FILE_APPEND);
	}
}


