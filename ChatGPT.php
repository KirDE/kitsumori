<?php
include 'config.php';
class ChatGPT
{
    private static $apiKey = 'REMOVED_HISTORICAL_SECRET'; // Replace this with your actual API key
    private static $apiURL = 'https://api.openai.com/v1/chat/completions';
    private static $imageURL = 'https://api.openai.com/v1/images';
	public static function query($prompt, $fixedPrompt = '') {
		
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
			"max_tokens" => 1024,
			"top_p" => 1,
			"frequency_penalty" => 0,
			"presence_penalty" => 0
		);
		self::log($data);
		
		$headers = array(
			'Content-Type: application/json',
			'Authorization: Bearer ' . self::$apiKey
		);
		
		$ch = curl_init(self::$apiURL);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		
		$response = curl_exec($ch);
		
		curl_close($ch);
		
		if ($response === false) {
			return 'Error: ' . curl_error($ch);
		} else {
			$response = json_decode($response, true);
			self::log($response);
			return $response['choices'][0]['message']['content'];
			//return json_encode(json_decode($response), JSON_PRETTY_PRINT);
		}
	}

    public static function imageEdit($prompt = '') {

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

        $ch = curl_init(self::$imageURL.'/edits');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);

        curl_close($ch);
var_dump($response);
        if ($response === false) {
            return 'Error: ' . curl_error($ch);
        } else {
            return json_encode(json_decode($response), JSON_PRETTY_PRINT);
        }
    }

    public static function imageCreate($prompt = '') {

        $prompt = empty($prompt) ? "A sunlit indoor lounge area with a pool containing a flamingo" : $prompt;
        $data = array(
            "model" => "dall-e-3",
            "prompt" => $prompt,
            "n" => 1,
            "size" => "1024x1024"
        );

        $headers = array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . self::$apiKey
        );

        $ch = curl_init(self::$imageURL.'/generations');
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
            return json_decode($response);
        }
    }

	private static function log($array) {
		$filename = "logs/gptLog_" . date("Y-m") . ".txt";
		$text = is_array($array) ? print_r($array, true) : $array;
		$log = date("Y-m-d H:i:s") . ';' . $text . "\n";
		file_put_contents($filename, $log, FILE_APPEND);
	}
}