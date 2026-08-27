<?php

namespace kirde\KobametalBot;

use kirde\KobametalBot\Helpers\StringsHelper;


class ChatGPT
{
    const OLD_MODEL = 'gpt-4.1';
    const CURRENT_MODEL = 'gpt-5.6';
    const MINI_MODEL = 'gpt-5-mini';
    const CURRENT_IMAGE_MODEL = 'gpt-image-2';
    const CURRENT_IMAGE_EDIT_MODEL = 'gpt-image-2';
    const MAX_OUTPUT_TOKENS = 10000;
    private static string $apiKey = '';
    private static string $apiURL = 'https://api.openai.com/v1/responses';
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

    public static function query($prompt, $fixedPrompt = '', $model = self::CURRENT_MODEL): string {
        $data = [
            'model' => $model,
            'input' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => $prompt
                        ]
                    ]
                ]
            ],
            'text' => [
                'verbosity' => 'medium'
            ],
            'reasoning' => [
                'effort' => 'low'
            ],
            'tools' => [
                [
                    'type' => 'web_search'
                ]
            ],
            'temperature' => 1.0,
            'frequency_penalty' => 0,
            'presence_penalty' => 0
        ];
        if (!empty($fixedPrompt)) {
            $data['instructions'] = $fixedPrompt;
        }

        $data['max_output_tokens'] = self::MAX_OUTPUT_TOKENS;
		self::log($data);
		$response = static::call(self::$apiURL, $data);
        $keepMarkdown = (stripos($prompt, 'markdown') !== false || stripos($fixedPrompt, 'markdown') !== false);
        return self::extractOutputText($response, $keepMarkdown);
	}

    public static function uploadImage($image, $prompt = '', $fixedPrompt = '', $model = self::CURRENT_MODEL)
    {
        $textContent = "";
        if (!empty($fixedPrompt)) {
            $textContent .= "System: " . $fixedPrompt . "\n";
        }
        if (!empty($prompt)) {
            $textContent .= "User: " . $prompt;
        }
        if (empty($textContent)) {
            $textContent = "Describe this image.";
        }

		$data = [
			'model' => $model,
			"input" => [
				[
					"role" => "user",
			        "content" => [
						[
							"type" => "input_text",
							"text" => $textContent
						],
						[
							"type" =>"input_image",
							"image_url" => "data:image/jpeg;base64,".base64_encode($image)
						]
					]
				]
            ],
				"max_output_tokens" => self::MAX_OUTPUT_TOKENS,
            "text" => [
                "verbosity" => "medium"
            ],
            "reasoning" => [
                "effort" => "medium"
            ]
		];
		self::log($data);
		$response = static::call(self::$apiURL, $data);
        $keepMarkdown = (stripos($prompt, 'markdown') !== false || stripos($fixedPrompt, 'markdown') !== false);
		return self::extractOutputText($response, $keepMarkdown);
	}

    public static function imageEdit($images, $prompt = '')
    {
        $prompt = empty($prompt) ? "Modify this image somehow related to Babymetal" : $prompt;
        
        $images = is_array($images) ? $images : [$images];
        $tmpFiles = [];

        $data = array(
            "model" => self::CURRENT_IMAGE_EDIT_MODEL,
            "prompt" => $prompt
        );
        foreach ($images as $index => $image) {
            $tmpFile = sys_get_temp_dir() . '/' . uniqid('img_', true) . '.png';
            file_put_contents($tmpFile, $image);
            $tmpFiles[] = $tmpFile;
            $data['image[' . $index . ']'] = new \CURLFile($tmpFile, 'image/png', 'image_' . $index . '.png');
        }

        $headers = array(
            'Authorization: Bearer ' . self::$apiKey
        );
        
        // Ensure we log what we send (remove the curl file so log is clean)
        $logData = $data;
        foreach (array_keys($logData) as $key) {
            if (str_starts_with($key, 'image[')) {
                $logData[$key] = '[File Content Uploaded]';
            }
        }
        self::log($logData);

        $ch = curl_init(self::$imageURL.'/edits');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        $curlErr = ($response === false) ? curl_error($ch) : '';
        curl_close($ch);
        foreach ($tmpFiles as $tmpFile) {
            @unlink($tmpFile);
        }

        if ($response === false) {
            self::log("CURL ERROR: " . $curlErr);
            return ['error' => 'API Error: ' . $curlErr];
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
		$curlErr = ($response === false) ? curl_error($ch) : '';
		curl_close($ch);
		if ($response === false) {
			return 'Error: ' . $curlErr;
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

    private static function extractOutputText($response, bool $keepMarkdown = false): string
    {
        if (!is_array($response)) {
            return '';
        }

        if (isset($response['error'])) {
            $msg = is_array($response['error']) ? json_encode($response['error'], JSON_UNESCAPED_UNICODE) : (string)$response['error'];
            return "API Error: " . $msg;
        }

        if (!empty($response['output_text']) && is_string($response['output_text'])) {
            return $keepMarkdown ? trim($response['output_text']) : self::formatLinks(trim($response['output_text']));
        }

        if (!empty($response['output']) && is_array($response['output'])) {
            foreach ($response['output'] as $outputItem) {
                if (empty($outputItem['content']) || !is_array($outputItem['content'])) {
                    continue;
                }
                foreach ($outputItem['content'] as $contentItem) {
                    if (!empty($contentItem['type']) && $contentItem['type'] === 'output_text' && isset($contentItem['text'])) {
                        return $keepMarkdown ? trim((string)$contentItem['text']) : self::formatLinks(trim((string)$contentItem['text']));
                    }
                    if (isset($contentItem['text']) && is_string($contentItem['text'])) {
                        return $keepMarkdown ? trim($contentItem['text']) : self::formatLinks(trim($contentItem['text']));
                    }
                }
            }
        }

        return '';
    }

    private static function formatLinks(string $text): string
    {
        return preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/', '<a href="$2">$1</a>', $text);
    }
}

