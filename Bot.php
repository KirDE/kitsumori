<?php

namespace kirde\KobametalBot;

// Unicode-Zeichen: http://apps.timwhitlock.info/emoji/tables/unicode


use CURLFile;
use kirde\KobametalBot\Helpers\StringsHelper;
use PDO;
set_time_limit (600);

// Klassenobjekt für Telegram-Bot
class Bot {
    const OFFLINE = false;
    const IMAGE_LIMIT = 3;
    // Select AI provider for bot commands: 'chatgpt' or 'gemini'
    const AI = 'chatgpt';

	public $botname;
	public $botApiToken;
	public $urlBase;
	public $messageId;
	public $chatId;
	public $userId;
	public $userName;
	public $settings = array();
	public $functions = array('chat', 'settings', 'image', 'song', 'music', 'game', 'psycho', 'summary');
	public $db;
	public $function;
	public $adminIds = ['810000015', '810000036'];
    public IncomingMessage $incomingMessage;
    public ChatActions $chatActions;

    public function __construct($botName, $botApiToken, $testMessage = null, $testChat = null) {
        include('config.php');
		$this->function = 'init';
		$this->botname = '@' . $botName;
		$this->botApiToken = $botApiToken;
		$this->urlBase = 'https://api.telegram.org/bot' . $this->botApiToken;
        if(!empty($testMessage) && !empty($testChat)) {
            $this->chatId = $testChat;
            $this->sendMessage($testMessage, ['chatId' => $testChat]);
            return true;
        }

		$this->incomingMessage = new IncomingMessage($botName);
        $this->log($this->incomingMessage->dataString); // Loggen der von Telegram übermittelten json-daten.
        $this->log(json_decode($this->incomingMessage->dataString, true)); // Loggen der von Telegram übermittelten json-daten.
		if(empty($this->incomingMessage->data["message"])) {
			return false;
		}

		$this->userId = $this->incomingMessage->data["message"]["from"]["id"]; // Absender-ID
		$this->chatId = $this->incomingMessage->data["message"]["chat"]["id"]; // Chat-Kanal-ID
		$this->messageId = $this->incomingMessage->data["message"]["message_id"]; // Message ID
		if (isset($this->incomingMessage->data["message"]["from"]["username"])) {
			$this->userName = $this->incomingMessage->data["message"]["from"]["username"]; // Username
		} else {
			$this->userName = '';
		}
		if($this::OFFLINE) {
			$this->sendMessage('Bot is offline due to Database maintenance. Please check again soon.');
			exit;
		}

		$this->db = $this->l_db();
		//check if a message exists
		if(!$this->db->has("bot_messages",
            ["AND" => [
                "bot_name" => $this->botname,
                "chat_id" => $this->incomingMessage->data['message']['chat']['id'],
                "message_id" => $this->incomingMessage->data['message']['message_id']
            ]])) {
			$this->db->insert("bot_messages", [
				"bot_name" => $this->botname,
				"message_id" => $this->incomingMessage->data['message']['message_id'],
				"user_id" => $this->incomingMessage->data['message']['from']['id'],
				"chat_id" => $this->incomingMessage->data['message']['chat']['id'],
				"type" => $this->incomingMessage->type,
				"message" => $this->incomingMessage->dbMessage,
			]);

		} else {
			//wir hatten schon diese Nachricht, einfach abbrechen
			exit;
		}



		$this->settings = $this->getSettings($this->userId); // Berechtigungen des Absenders ermitteln

		$this->register(); // Benutzer registrieren
        $this->chatActions = new ChatActions($this);
        $this->Work(); // Let the baby dance!
        return true;
    }

    // --- AI provider helpers ---
    private function aiProviderClass(): string {
        switch (strtolower(self::AI)) {
            case 'gemini':
                return __NAMESPACE__ . '\\Gemini';
            case 'chatgpt':
            default:
                return __NAMESPACE__ . '\\ChatGPT';
        }
    }

    public function aiQuery($prompt, $fixedPrompt = '') {
        $provider = $this->aiProviderClass();
        return $provider::query($prompt, $fixedPrompt);
    }

    public function aiUploadImage($image, $fixedPrompt = '') {
        $provider = $this->aiProviderClass();
        return $provider::uploadImage($image, $fixedPrompt);
    }

    public function aiImageCreate($prompt = '') {
        $provider = $this->aiProviderClass();
        return $provider::imageCreate($prompt);
    }

    // " L O C A L   D A T A B A S E "
    private function l_db() {
        global $dbUser, $dbPass, $dbPort, $dbPrefix;
        return new medoo([
            'database_type' => 'mysql',
            'database_name' => 'ingress_missions',
            'server' => 'localhost',
            'username' => $dbUser,
            'password' => $dbPass,
            'charset' => 'utf8mb4',
            'port' => $dbPort,
            'prefix' => $dbPrefix,
            'option' => [
                PDO::ATTR_CASE => PDO::CASE_NATURAL
            ]
        ]);
    }


	// Der User-Datensatz wird angelegt bzw. aktualisiert.
	public function register() {

		// Datensatz wird nur beachtet, sofern ein Benutzername angegeben wurde.
		if (isset($this->incomingMessage->data["message"]["from"])) {

			// Datensatz anlegen, sofern nicht vorhanden, ansonsten aktualisieren
			if(!$this->db->has("bot_users", ["AND"=>["bot_name" => $this->botname, "user_id" => $this->incomingMessage->data["message"]["from"]["id"]]])) {

				// Benutzerdatensatz anlegen
				$this->db->insert("bot_users", [
					"bot_name" => $this->botname,
					"user_id" => $this->incomingMessage->data["message"]["from"]["id"],
					"user_first_name" => $this->incomingMessage->data["message"]["from"]["first_name"] ?: '',
					"user_last_name"=>(isset($this->incomingMessage->data["message"]["from"]["last_name"])? $this->incomingMessage->data["message"]["from"]["last_name"] : ''),
					"user_username"=>(empty($this->incomingMessage->data["message"]["from"]["username"]) ? null : $this->incomingMessage->data["message"]["from"]["username"]),
					"#reg_date"=>"NOW()"
				]);
				$this->sendMessage("New User: ".
					$this->incomingMessage->data["message"]["from"]["username"].
					"(".($this->incomingMessage->data["message"]["from"]["first_name"]?:'')." ".
					(!empty($this->incomingMessage->data["message"]["from"]["last_name"])? $this->incomingMessage->data["message"]["from"]["last_name"] :''). ")" .
					"\n/settings_query_user_".
					$this->incomingMessage->data["message"]["from"]["id"]
					, ['chatId'=>810000036]);

			} else {

				// Datensatz aktualisieren
				$this->db->update("bot_users", [
					"user_first_name" => $this->incomingMessage->data["message"]["from"]["first_name"],
					"user_last_name"=>isset($this->incomingMessage->data["message"]["from"]["last_name"])? $this->incomingMessage->data["message"]["from"]["last_name"] : '',
					"user_username"=>isset($this->incomingMessage->data["message"]["from"]["username"])? $this->incomingMessage->data["message"]["from"]["username"] : '',
				], [
						"AND"=>["bot_name" => $this->botname, "user_id" => $this->incomingMessage->data["message"]["from"]["id"]]
					]
				);

			}
		}
	}

	// Kommandohandling
	public function work() {
        $this->log($this->incomingMessage->data);
        //кккомбо
        $this->chatActions->comboCheck();

		if (in_array($this->incomingMessage->type, ['text', 'bot_command', 'emoji'])) {
			$textMessage = $this->incomingMessage->data['message']['text'];
            $this->processTextMessage($textMessage);
		} else if(isset($this->incomingMessage->data['message']['photo'])) {
            if(!empty($this->incomingMessage->data['message']['caption'])) {
                $this->processTextMessage($this->incomingMessage->data['message']['caption']);
            }
			if($this->get_state('game') == 'running') {
				$photo = $this->getPhoto($this->incomingMessage->data['message']['photo']);
				$this->gameCompare($photo);
			}
		} else if( isset($this->incomingMessage->data['message']['new_chat_members'])) {
			$new_members = $this->incomingMessage->data['message']['new_chat_members'];
			foreach ($new_members as $new_member) {
				$first_name = $new_member['first_name'];
				$username = isset($new_member['username']) ? '@' . $new_member['username'] : '';
				$mention = empty($username) ? "<a href='tg://user?id=" . $new_member['id'] . "'>" . htmlspecialchars($first_name) . "</a>" : $username;
				$this->sendMessage("Привет и добро пожаловать, кицуне " . $mention . ". Какая твоя любимая песня BABYMETAL? ");
			}
		}

	}

    private function processTextMessage($textMessage) {
        if (substr($textMessage, 0, 1) == '/') {

            $textMessage = str_ireplace($this->botname, "", $textMessage);
            // Kommando und Parameter trennen. Parameter in Array
            // Parameter können auch mit '_' an das Kommando gehängt werden.
            $Param = array();
            if (strpos($textMessage, ' ') === false) {
                $TempArray = explode('_', $textMessage, 2);
                $Cmd = $TempArray[0];
                if (isset($TempArray[1])) {
                    $Param = explode('_', $TempArray[1], 3); // Bei verketteten Parametern fix 3 Stück, um Usernamen mit '_' zu unterstützen.
                }
            } else {
                $TempArray = explode(' ', $textMessage, 2);
                $Cmd = $TempArray[0];
                if (isset($TempArray[1])) {
                    $Param = explode(' ', $TempArray[1]); // Parameter nach Belieben
                }
            }

            switch (strtolower($Cmd)) {
                case '/start';
                case '/help';
                    $this->function = 'help';
                    $this->function_help($Param);
                    break;

                case '/settings';
                    $this->function = 'settings';
                    $this->function_settings($Param);
                    break;

                case '/chat';
                case '/c';
                    $this->function = 'chat';
                    $this->function_chat($Param);
                    break;

                case '/question';
                case '/q';
                    $this->function = 'question';
                    $this->function_question($Param);
                    break;

                case '/summary';
                case '/s';
                    $this->function = 'summary';
                    $this->function_summary();
                    break;

                case '/image';
                case '/i';
                    $this->function = 'image';
                    $this->function_image($Param);
                    break;

                case '/translate';
                case '/t';
                    $this->function = 'translate';
                    $this->function_translate($Param);
                    break;


                case '/creativity';
                    //$this->function = 'creativity';
                    //$this->function_creative();
                    break;

                case '/song';
                    $this->function = 'song';
                    $this->function_song($Param);
                    break;

                case '/psycho';
                case '/p';
                    $this->function = 'psycho';
                    $this->function_psycho($Param);
                    break;

                case '/music';
                case '/m';
                    $this->function = 'music';
                    $this->function_song_file($Param);
                    break;

                case '/game';
                    $this->function = 'game';
                    $this->function_game();
                    break;

                case '/game_secret';
                    $this->function = 'game_secret';
                    $this->function_game_secret($Param);
                    break;

                case '/u';
                case '/user';
                    $this->function = 'user';
                    $this->function_user($Param);
                    break;

                default;
            }
        } else {
            if($this->incomingMessage->data["message"]["from"]["id"] == 810000036) {
                //TODO: debugging
            }
            //mat check
            $this->chatActions->chatCheck($textMessage);
            //instagram check
            if(stripos($textMessage, 'instagram') !== false
                || stripos($textMessage, 'youtu') !== false
                || stripos($textMessage, 'reel/') !== false
                || (stripos($textMessage, 'facebook') !== false && stripos($textMessage, 'videos') !== false)
                || stripos($textMessage, 'tiktok') !== false) {
                $this->instaDownload($textMessage);
            }
            //spotify check
            if(stripos($textMessage, 'spotify') !== false) {
                if($this->chatRestriction()) return;
                $this->spotifyDownload($textMessage);
            }
            //chat message content detection
            $this->chatActions->emojiCheck($textMessage);
            $this->chatActions->keywordCheck($textMessage);

        }
    }

	private function getPhoto($photos) {
		$file_id = end($photos)['file_id'];

		$file_path = $this->getFilePath($file_id);

		if ($file_path) {
			$file_url = 'https://api.telegram.org/file/bot' . $this->botApiToken . '/' . $file_path;

			$local_file_path = 'images/' . basename($file_path);
			$file = file_get_contents($file_url);
			file_put_contents($local_file_path, $file);
			return $file;
		}
        return false;
	}

	private function getFilePath($file_id) {
		$url = $this->urlBase . '/getFile?file_id=' . $file_id;
		$response = json_decode(file_get_contents($url), true);

		if ($response['ok']) {
			return $response['result']['file_path'];
		}
		return false;
	}


	// Berechtigungen aus der Datenbank lesen
	public function getSettings($UserId) {

		$result = $this->db->get("bot_settings", [
			"value"
		], [
				"AND"=>[
					"bot_name" => $this->botname,
					"user_id" => $UserId,
					"setting"=>"settings"
				]
			]
		);

		if (isset($result['value'])) {
			$Settings = json_decode(gzinflate(base64_decode($result['value'])), TRUE);
			ksort($Settings);
			return $Settings;
		} else {
			$Settings = array();
			$Settings_encoded = base64_encode(gzdeflate(json_encode($Settings), 9));

			$this->db->insert("bot_settings", [
					"bot_name" => $this->botname,
					"user_id" => $UserId,
					"setting"=>"settings",
					"value" => $Settings_encoded
				]
			);
			ksort($Settings);
			return $Settings;
		}

	}


	// Berechtigungen in Datenbank schreiben.
	public function updateSettings($UserId, $Settings) {

		// Nicht bekannte Funktionen entfernen.
		foreach (array_keys($Settings) as $Key) {
			if (array_search($Key, $this->functions, TRUE) === false) {
				unset($Settings[$Key]);
			}
		}

		// Noch nicht definierte Funktionen als deaktiviert markieren.
		foreach ($this->functions as $Function) {
			if (!isset($Settings[$Function])) {
				$Settings[$Function] = 0;
			}
		}

		$Settings_encoded = base64_encode(gzdeflate(json_encode($Settings), 9));

		$this->db->update("bot_settings", [
			"value" => $Settings_encoded
		], [
				"AND"=>[
					"setting"=>"settings",
					"bot_name" => $this->botname,
					"user_id" => $UserId
				]
			]
		);

		return $Settings;
	}


	// UserId zu UserNamen aus DB lesen Basis ist bot_users
	public function getUserId($UserName) {

		$GetUserId = false;

		$result = $this->db->get("bot_users", [
			"user_id"
		], [
				"AND"=>[
					"bot_name" => $this->botname,
					"user_username" => $UserName
				]
			]
		);

		if (isset($result['user_id'])) {
			$GetUserId = $result['user_id'];
		}
		return $GetUserId;

	}

    protected function send($url, $postString, $retries = 0) {
        $ch = curl_init();
        curl_setopt ($ch, CURLOPT_URL, $url);
        curl_setopt ($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt ($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt ($ch, CURLOPT_POST, true);
        curl_setopt ($ch, CURLOPT_POSTFIELDS, $postString);
        $response = curl_exec($ch);
        if(empty($response)) {
            if($retries < 3) {
                sleep(10);
                $retries ++;
                $this->send($url, $postString, $retries);
            }
        }
        $this->log($response);
        curl_close($ch);
    }

	// Nachricht in den Chat-Kanal senden
	public function sendMessage($text, $param = []) {
        $text = StringsHelper::sanitizeTelegramHtml($text);
        $this->log("SanitizedBeforeSplit" . $text);
		$messages = StringsHelper::splitTelegramHtmlMessage($text);
		if(empty($param['chatId'])) {
			$chatId = $this->chatId;
		} else {
			$chatId = $param['chatId'];
		}
		if(count($messages) > 1 && empty($param['allowfile']) || count($messages) == 1) {
			foreach ($messages as $text) {
				$param['tryCount'] = empty($param['tryCount']) ? 0 : $param['tryCount'];
                $post_string = [];
                if(!empty($param['parse_mode'])) {
                    $post_string["parse_mode"] = $param['parse_mode'];
                } else if (empty($param['nohtml'])) {
                    $post_string["parse_mode"] = "html";
                }
    $post_string["chat_id"] = $chatId;
    $post_string["text"] = $text;
    if(!empty($param['reply_to_message_id'])) {
                $post_string["reply_to_message_id"] = $param['reply_to_message_id'];
            } else if(!empty($param['reply'])) {
                $post_string["reply_to_message_id"] = $this->messageId;
            }
				//$url = $UrlBase.'/sendmessage?&parse_mode=html&chat_id='.$chatId.'&text='.urlencode($text);
				$url = $this->urlBase."/sendMessage";
				if(!empty($param['nopreview'])) $post_string["disable_web_page_preview"] = 1;
				if(!empty($param['reply_markup'])) $post_string["reply_markup"] = $param['reply_markup'];
                $this->log($post_string);
                $this->send($url, $post_string);
			}
		} else {
			$filename = "dumps/dump_".date("YmdHis").".txt";
			$fp = fopen($filename, "w");
			fwrite($fp, str_replace(",{", ",\n{", $text));
			fclose($fp);
			//$file_name_with_full_path = realpath($filename);
			$this->sendDocument($filename);
		}
		$this->log($this->db->log());
		if(!empty($this->db->error()[1])) {
			$this->log($this->db->error());
		}
	}

    public function sendDocument($path, $param = []) {
        $post = array('chat_id' => $this->chatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        $post['document'] = new CurlFile($path);
        $url = $this->urlBase."/sendDocument";
        $this->send($url, $post);
    }

    public function sendPhoto($path, $param = []) {
        $post = array('chat_id' => $this->chatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        if(!empty($param['caption'])) {
            $post['caption'] = $param['caption'];
        }
        $post['photo'] = new CurlFile($path);
        $url = $this->urlBase."/sendPhoto";
        $this->send($url, $post);
    }

    public function sendVideo($video, $param = []) {
        $post = array('chat_id' => $this->chatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        if(!empty($param['caption'])) {
            $post['caption'] = $param['caption'];
        }
        if(!empty($param['width'])) {
            $post['width'] = $param['width'];
        }
        if(!empty($param['height'])) {
            $post['height'] = $param['height'];
        }
        if(!empty($param['duration'])) {
            $post['duration'] = $param['duration'];
        }
        if(!empty($param['supports_streaming'])) {
            $post['supports_streaming'] = $param['supports_streaming'];
        }
        if (filter_var($video, FILTER_VALIDATE_URL)) {
            $post['video'] = $video;
            $this->log($post);
        } else {
            $post['video'] = new CurlFile($video);
        }

        $url = $this->urlBase."/sendVideo";
        $this->send($url, $post);
    }

    // Send one or multiple images in a single message. If multiple paths are provided,
    // Telegram sendMediaGroup is used; if a single path is provided, sendPhoto is used.
    public function sendImage($paths, $param = []) {
        if (is_array($paths)) {
            $count = count($paths);
            if ($count === 0) return;
            if ($count === 1) {
                $this->sendPhoto($paths[0], $param);
                return;
            }
            $this->sendMediaGroup($paths, $param);
        } else if (is_string($paths)) {
            $this->sendPhoto($paths, $param);
        }
    }

    // Internal helper to send a media group of photos as one album message
    protected function sendMediaGroup(array $paths, $param = []) {
        $post = array('chat_id' => $this->chatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        $media = [];
        foreach ($paths as $i => $path) {
            $attachName = 'photo' . $i;
            $item = [
                'type' => 'photo',
                'media' => 'attach://' . $attachName,
            ];
            if ($i === 0 && !empty($param['caption'])) {
                $item['caption'] = $param['caption'];
            }
            $media[] = $item;
            $post[$attachName] = new CurlFile($path);
        }
        $post['media'] = json_encode($media);
        $url = $this->urlBase . "/sendMediaGroup";
        $this->send($url, $post);
    }

    public function sendAudio($audio, $param = []) {
        $post = array('chat_id' => $this->chatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->messageId;
        }
        if(!empty($param['title'])) {
            $post['title'] = $param['title'];
        }
        if(!empty($param['performer'])) {
            $post['performer'] = $param['performer'];
        }
        if(!empty($param['duration'])) {
            $post['duration'] = $param['duration'];
        }
        if (filter_var($audio, FILTER_VALIDATE_URL)) {
            $post['audio'] = $audio;
            $this->log($post);
        } else {
            $post['audio'] = new CurlFile($audio);
        }

        $url = $this->urlBase."/sendAudio";
        $this->send($url, $post);
    }

    // Delete a message by chat and message id
    public function deleteMessage($chatId, $messageId) {
        $post = [
            'chat_id' => $chatId,
            'message_id' => $messageId
        ];
        $url = $this->urlBase . "/deleteMessage";
        $this->send($url, $post);
    }


	// Bot-Aktivität protokollieren
	public function log($text) {
		$filename = "logs/log_" . date("Y-m") . ".txt";
		$text = is_array($text) ? print_r($text, true) : $text;
		$log = date("Y-m-d H:i:s") . ';' . $this->userId . ';' . $this->userName . ';' . $this->function . ";\n" . $text . "\n";
		file_put_contents($filename, $log, FILE_APPEND);
	}


	// Bot-Berechtigungen anpassen
	// Diese Funktion lässt sich nur mit der Berechtigungn 'admin' ausführen
	// Als Notfall ist UserId 810000015 hardcoded admin.
	public function function_settings($Param) {

		if ($this->checkPermissions('admin') or in_array($this->incomingMessage->data["message"]["from"]["id"], $this->adminIds)) {

			switch ($Param[0]) {
				case 'allow';

					$Function = $Param[1];
					$UserId = $Param[2];
					if ($UserId !== false) {
						$Settings = $this->getSettings($UserId);
						$Settings[$Function] = 1;
						$this->updateSettings($UserId, $Settings);
						$this->log('modify permissions: ' . $this->userName . ' - ' . $Function. ' - ' . 'allow');
						$this->sendMessage('Die Berechtigungen für '.$this->userName.' auf Funktion ' . $Function . ' wurden gewährt.', ['nohtml'=>1]);
						$this->function_settings(['query', 'user', $this->userName]);
					}

					break;
				case 'deny';

					// Berechtigungen entziehen

					$Function = $Param[1];
					$UserName = $Param[2];
					$UserId = $this->getUserId($UserName);
					if ($UserId !== false) {
						$Settings = $this->getSettings($UserId);
						$Settings[$Function] = 0;
						$this->updateSettings($UserId, $Settings);
						$this->log('modify permissions: ' . $UserName . ' - ' . $Function. ' - ' . 'deny');
						$this->sendMessage('Die Berechtigungen für '.$UserName.' auf Funktion ' . $Function . ' wurden entzogen.');
						$this->function_settings(['query', 'user', $UserName]);
					}

					break;
				case 'query';
					// Berechtigungen abfragen

					switch ($Param[1]) {
						case 'user';

							if (isset($Param[2])) {

								// 'Einzelner Benutzer
								$UserName = $Param[2];
								$UserId = $this->getUserId($UserName);
								if ($UserId !== false) {
									$Settings = $this->getSettings($UserId);
									$Settings = $this->updateSettings($UserId, $Settings);
									$Message = 'Berechtigungen für '.$UserName.':'."\n"."\n";
									foreach (array_keys($Settings) as $Key) {
										$Message .= ($Settings[$Key] ? "\xE2\x9C\x85" : "\xE2\x9D\x8C");
										$Message .= ' ' . $Key . ' - ';
										if ($Settings[$Key] == 0) {
											$Message .= '/settings_allow_'.$Key.'_'.$UserName;
										} else {
											$Message .= '/settings_deny_'.$Key.'_'.$UserName;
										}
										$Message .= "\n";
									}
									$this->sendMessage($Message, ['nohtml'=>1]);
								}
							} else {

								// Benutzerübersicht
								$result = $this->db->select("bot_users", [
									"user_username"
								], [
										"bot_name" => $this->botname,
										"ORDER"=>"user_username"
									]
								);
								$Message = '';
								foreach ($result as $UserId) {
									$Message .= $UserId['user_username'] . ' /settings_query_user_' . $UserId['user_username'] . "\n";
								}
								$this->sendMessage($Message);
							}
							break;

						// Abfragen berechtigter Personen nach Funktion
						case 'permissions';
							if (isset($Param[2])) {
								$Function = $Param[2];

								// Berechtigungsabfrage nur durchführen, wenn die Funktion auch bekannt ist.
								if (array_search($Function, $this->functions, TRUE) !== false) {
									$db = l_db();
									$result = $this->db->select("bot_users", [
										"user_id",
										"user_username"
									],
										[
											"bot_name" => $this->botname,
											"ORDER"=>"user_username"
										]
									);
									$Message = '';
									foreach ($result as $dataset) {
										$Settings = $this->getSettings($dataset['user_id']);
										if (isset($Settings)) {
											$Message .= ($Settings[$Function] ? "\xE2\x9C\x85" : "\xE2\x9D\x8C");
											$Message .= ' ' . $dataset['user_username'] . ' ';
											$Message .= ($Settings[$Function] ? '/settings_deny_' : '/settings_allow_');
											$Message .= $Function . '_' . $dataset['user_username'] . "\n";
										}
									}
									$this->sendMessage($Message);
								} else {
									$Message = "Berechtigungen nach Funktion\n\n";
									foreach ($this->functions as $Function) {
										$Message .= "/settings_query_permissions_" . $Function . "\n";
									}
									$this->sendMessage($Message);
								}

							} else {
								$Message = "Berechtigungen nach Funktion\n\n";
								foreach ($this->functions as $Function) {
									$Message .= "/settings_query_permissions_" . $Function . "\n";
								}
								$this->sendMessage($Message);
							}

							break;

						default;
							$Message = "Abfragen von Berechtigungen\n\n";
							$Message .= "";
							$this->sendMessage($Message);

					}
					break;
				default;
					$Message = "/settings_query_user\nÜbersicht aller Bot-Benutzer.\n\n";
					$Message .= "/settings_query_permissions\nAbfragen vergebener Benutzerrechte.";
					$this->sendMessage($Message);
			}
		}
	}


	// Prüfen, ob die Berechtigungen für eine bestimmte Funktion vorhanden sind.
	public function checkPermissions($Function) {
		$PermissionSet = false;
		if (isset($this->settings[$Function])) {
			if ($this->settings[$Function] == 1) {
				$PermissionSet = TRUE;
			}
		}
		return $PermissionSet;
	}


	// Hilfe
	// Basisfunktion
	public function function_help($Param) {

		$this->log('Request help');

		$Message = "Я Коба великий и усатый!\n\n";

		$Message .= "/help\nShows this text.\n";

		if ($this->checkPermissions('admin')) {
			$Message .= "/settings\nSetting management of the bot!\n\n";
		}

		$this->sendMessage($Message);
	}

	public function set_setting($setting, $value) {
		if(!$this->db->has("bot_settings", ["AND"=>["bot_name" => $this->botname, "user_id" => $this->userId, "setting" => $setting]])) {
			$this->db->insert("bot_settings", ["bot_name" => $this->botname, "user_id" => $this->userId, "setting" => $setting, "value" => $value]);
		} else {
			$this->db->update("bot_settings", ["value" => $value], ["AND"=>["bot_name" => $this->botname, "user_id" => $this->userId, "setting" => $setting]]);
		}
	}

	public function get_setting($setting) {
		$value = $this->db->get("bot_settings", "value", ["AND"=>["bot_name" => $this->botname, "user_id" => $this->userId, "setting" => $setting]]);
		if($value) {
			return $value;
		} else {
			return false;
		}
	}
	public function remove_setting($setting) {
		$this->db->delete("bot_settings", ["AND"=>["bot_name" => $this->botname, "user_id" => $this->userId, "setting" => $setting]]);
	}
	public function set_state($state, $value) {
		if(!$this->db->has("bot_state", ["AND"=>["bot_name" => $this->botname, "state" => $state]])) {
			$this->db->insert("bot_state", ["bot_name" => $this->botname, "state" => $state, "value" => $value]);
		} else {
			$this->db->update("bot_state", ["value" => $value], ["AND"=>["bot_name" => $this->botname, "state" => $state]]);
		}
	}

	public function get_state($state) {
		$value = $this->db->get("bot_state", "value", ["AND"=>["bot_name" => $this->botname, "state" => $state]]);
		if($value) {
			return $value;
		} else {
			return false;
		}
	}

	public function function_chat($Param) {
		if(!count($Param)) {
            $this->function_question($Param);
        } else {
            include 'ChatGPT.php';
            $fixed = 'You are ChatGPT, a helpful assistant.
            Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.';
            $message = $this->aiQuery(implode(' ', $Param), $fixed);
            $this->sendMessage($message, ['reply' => true]);
        }
    }

	public function function_question($Param) {
		if(!count($Param)) {
            $Param = explode(' ', 'поворчи, как это сделал бы коба');
        }
        include 'ChatGPT.php';
        $fixed = 'Ты одна из участниц группы BABYMETAL или MOMO-Metal или Коба-метал. 
        Не упоминай об этом и не предлагай помочь как ИИ. Не здоровайся. 
        Отвечай на том же языке, как к тебе обращаются. 
        Старайся отвечать только на поставленный вопрос правдоподобно и реалистично, не упоминая что ты ИИ. 
        Если вопрос слишком технический или вне сферы возможных знаний BABYMETAL, то отшутись. 
        Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.
        Подписывай сообщение именем того, кто отвечал.';
        $message = $this->aiQuery(implode(' ', $Param), $fixed);
        $this->sendMessage($message, ['reply' => true]);
    }
	public function function_psycho($Param) {
		if(!count($Param)) {
            $Param = explode(' ', BabymetalSongs::songName());
        }
        $fixed = 'Ты психолог, который специализируется на BABYMETAL. 
        Тебе назовут примерно песню BABYMETAL или ту, где они принимали участие и ты должен проанализировать её содержимое и составить психологический портрет того, кому она нравится.
        отвечай обращаясь к человеку на ты, не упоминай что ты ИИ. 
        Если песня не не имеет отношения к BABYMETAL, то скажи о том, что не видишь связи этой песни с BABYMETAL и не анализируй. 
        Не предлагай ничего.';
        $message = $this->aiQuery(implode(' ', $Param), $fixed);
        $this->sendMessage($message, ['reply' => true]);
    }
	public function function_image($Param) {
        if ($this->chatRestriction()) return;
        $messages = $this->db->select("bot_messages", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], "*", [
            "AND" => [
                "bot_messages.user_id" => $this->userId,
                "bot_messages.bot_name" => $this->botname,
                "bot_messages.chat_id" => $this->chatId,
                "bot_messages.date[>=]" => date('Y-m-d H:i:s', strtotime('-6 hours')),
                "bot_messages.message[~]" => "/i"
            ],
            "ORDER" => ["bot_messages.message_id" => "ASC"]
        ]);
        if ($messages && count($messages) > self::IMAGE_LIMIT) {
            $this->sendMessage('6 hours limit reached (' . count($messages) . ' / ' . self::IMAGE_LIMIT . '), come back in 6 hrs', ['reply' => true]);
            return;
        }
        $request = count($Param) ? implode(' ', $Param) : 'Случайная картинка о BABYMETAL';
        include 'ChatGPT.php';
        $fixed = 'Create a prompt for image generator somehow related to BABYMETAL taking in count user request. Output only prompt without any additional text.';
        $prompt = $this->aiQuery($request, $fixed);
        //$this->sendMessage($prompt, ['reply' => true]);
        $image = $this->aiImageCreate($prompt);
        if (!empty($image['data'])) {
            $localPath = 'images/' . time() . '.png';
            file_put_contents($localPath, base64_decode($image['data']));
            $this->sendPhoto($localPath, ['reply' => true]);
        } else if (!empty($image['error'])) {
            $this->sendMessage($image['error'], ['reply' => true]);
        } else {
            $this->sendMessage('Unknown error', ['reply' => true]);
        }
    }

    public function function_creative() {

        $messages = $this->db->select("bot_messages", [
            "[>]bot_users" => [
                "user_id" => "user_id",
                "bot_name" => "bot_name"
            ]
        ], "*", [
            "AND" => [
                "bot_messages.bot_name" => $this->botname,
                "bot_messages.chat_id" => $this->chatId,
                "bot_messages.message[~]" => "/i"
            ],
            "ORDER" => ["bot_messages.message_id" => "DESC"],
            "LIMIT" => 100
        ]);
        if ($messages) {
            $formattedMessages = [];
            foreach ($messages as $message) {
                $username = $message['user_username'] ?: trim($message['user_first_name'] . ' ' . $message['user_last_name']);
                $formattedMessages[] = $username . ': ' . $message['message'];
            }
            $formattedMessages = array_reverse($formattedMessages);
            $fixed = 'You get a lines of each separate request for image generation, related to Babymetal. Add to each line in the beginning the creativity index and return the list. 1 is not creative at all, 10 very creative.';
            $summary = $this->aiQuery(implode("\n", $formattedMessages), $fixed);
            $this->sendMessage($summary, ['reply' => true]);
        } else {
            $this->sendMessage('No messages for creativity check found', ['reply' => true]);
        }
    }

    public function function_summary() {
        $replyToMessage = empty($this->incomingMessage->data['message']['reply_to_message']['message_id'])? null : $this->incomingMessage->data['message']['reply_to_message']['message_id'];
        if ($replyToMessage) {
            $messages = $this->db->select("bot_messages", [
                "[>]bot_users" => [
                    "user_id" => "user_id",
                    "bot_name" => "bot_name"
                ]
            ], "*", [
                "AND" => [
                    "bot_messages.bot_name" => $this->botname,
                    "bot_messages.chat_id" => $this->chatId,
                    "bot_messages.message_id[>=]" => $replyToMessage,
                    "bot_messages.type" => "text"
                ],
                "ORDER" => ["bot_messages.message_id" => "ASC"],
                "LIMIT" => 10000
            ]);
        } else {
            $messages = $this->db->select("bot_messages", [
                "[>]bot_users" => [
                    "user_id" => "user_id",
                    "bot_name" => "bot_name"
                ]
            ], "*", [
                "AND" => [
                    "bot_messages.bot_name" => $this->botname,
                    "bot_messages.chat_id" => $this->chatId,
                    "bot_messages.type" => "text"
                ],
                "ORDER" => ["bot_messages.message_id" => "DESC"],
                "LIMIT" => 100
            ]);
        }
        if ($messages) {
            //сортировка по возрастанию
            usort($messages, function($a, $b) {
                return $a['id'] <=> $b['id'];
            });
            $formattedMessages = [];
            foreach ($messages as $message) {
                $username = trim($message['user_first_name'] . ' ' . $message['user_last_name']);
                $username = empty($username) ? $message['user_username'] : $username;
                $formattedMessages[] = $message['message_id'] . ' | '.$username . ': ' . $message['message'];
            }
            $fixed = 'Here is a telegram chat snippet. 
            Create a summary of this conversation in the language used in the chat. 
            Group it by topics. Include all important details and facts in the summary.
            Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только эти поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности. Старайся использовать теги экономно.
            К некоторым топикам добавляй ссылки прямо в текст, не упоминая айди сообщения. Only for link generation use chat id: ' . str_replace('-100', '', $this->chatId) . ' and message id from the beginning of each message line.
            ';
            $summary = $this->aiQuery(implode("\n", $formattedMessages), $fixed);
            $this->sendMessage($summary, ['reply' => true]);
        } else {
            $this->sendMessage('No messages for summary found', ['reply' => true]);
        }
    }

    // /t or /translate
    public function function_translate($Param) {
        // Must be a reply to a message
        $reply = $this->incomingMessage->data['message']['reply_to_message'] ?? null;
        if (!$reply) {
            $this->sendMessage('Use this command as a reply to the message you want to translate', ['reply' => true, 'nohtml' => 1]);
            return;
        }

        // Determine source text to translate
        $source = '';
        if (!empty($reply['text'])) {
            $source = $reply['text'];
        } elseif (!empty($reply['caption'])) {
            $source = $reply['caption'];
        }
        if (empty($source)) {
            $this->sendMessage('There is no text to translate in the replied message', ['reply' => true, 'nohtml' => 1]);
            return;
        }

        // Target language (default: Russian)
        $targetLang = 'Russian';
        if (!empty($Param)) {
            $targetLang = trim(implode(' ', $Param));
        }

        // Build prompt similar to /q but for translation
        include 'ChatGPT.php';
        $fixed = 'You are a professional translator. Translate the user-provided text into ' . $targetLang . '.\n'
            . 'Keep the original tone and meaning, be concise and natural.\n'
            . 'If the text already appears to be in ' . $targetLang . ', still rewrite it more naturally in ' . $targetLang . '.\n'
            . 'Return only the translated text without any explanations, prefaces, or quotes.\n'
            . 'Add a title in the beginning: "<b>Translated to <language></b>\n". Replace <language> with the language you translated to.\n'
            . 'Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML‑сущности. Используй теги экономно.';

        $translation = $this->aiQuery($source, $fixed);

        // Reply to the original message, not to the command
        $originalMessageId = $reply['message_id'];
        $this->sendMessage($translation, ['reply_to_message_id' => $originalMessageId]);

        // Delete the command message (/t ...)
        try {
            $this->deleteMessage($this->chatId, $this->messageId);
        } catch (\Throwable $e) {
            $this->log('Delete message failed: ' . $e->getMessage());
        }
    }

    public function function_user($param) {
        if(!in_array($this->userId, $this->adminIds) || !$this->chatId == -1009000000002) {
            return;
        }
        $user = $this->db->get("bot_users", "*", [
            "AND" => [
                "bot_name" => $this->botname,
                "user_username" => str_replace('@', '', $param)
            ]
        ]);
        if($user) {
            $messages = $this->db->select("bot_messages", "*", [
                "AND" => [
                    "bot_name"   => $this->botname,
                    "chat_id"    => -1009000000001, //$this->chatId,
                    "user_id"    => $user['user_id'],
                    "type"       => "text"
                ],
                "ORDER" => ["message_id" => "ASC"],
                "LIMIT" => 10000
            ]);

            if ($messages) {
                $formattedMessages = [];
                foreach ($messages as $message) {
                    $formattedMessages[] = $message['message'];
                }
                $fixed = 'Это все сообщения от одного пользователя. Проанализируй их и составь наиболее подробное его описание. Личные данные (имя, возраст, расположение), увлечения, желания итд.
                    Если информация не доступна напрямую, то предположи исходя из косвенных признаков.
                    Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только эти поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности. Старайся использовать теги экономно.
                    ';
                $summary = $this->aiQuery(implode("\n", $formattedMessages), $fixed);
                $this->sendMessage($summary, ['reply' => true]);
            } else {
                $this->sendMessage('Сообщений от этого пользователя не найдено', ['reply' => true]);
            }
        } else {
            $this->sendMessage('Пользователь не найден', ['reply' => true]);
        }
    }

    public function function_song($Param) {
        $message = BabymetalSongs::songName();
        $this->sendMessage($message, ['reply' => true]);
    }
    public function function_song_file($Param) {
        $songs = new BabymetalSongs();
        if(!count($Param)) {
            $track = $songs->songFile();
        } else {
            $request = implode(' ', $Param);
            $songList = BabymetalSongs::songFiles();
            include 'ChatGPT.php';
            $fixed = 'Find out the babymetal song from the user request in the following file list. 
            Output only one filepath without any additional text and quotes. 
            If there are multiple paths, choose one random' . json_encode($songList);
            $track = $this->aiQuery($request, $fixed);
        }
        $music = new Helpers\Music($track);
        $this->sendAudio($track, [
            'reply' => true,
            'title' => $music->getTitle(),
            'performer' => $music->getArtist(),
            'duration' => $music->getDuration(),
        ]);
    }
	public function function_game() {
		$gameState = $this->get_state('game');
		if($gameState == 'running') {
			$this->set_state('game', 'stop');
			$message = 'Игра остановлена!';
		} else {
			$this->set_state('game', 'running');
			$message = 'Игра началась!';
		}
		$this->sendMessage($message);
	}

	public function function_game_secret($params) {
        $this->set_state('game_secret', implode(' ', $params));
		$this->sendMessage("Песня загадана: <b>" . implode(' ', $params) . "</b>");
	}
	public function gameCompare($photo) {
		$gameSecret = $this->get_state('game_secret');
		$fixed = 'Какая песня BABYMETAL играет на этом скриншоте. Только название песни, никакого сопроводительного текста. Если название совпадёт с "' . $gameSecret . '". напиши "Угадано! <название песни>"' ;
  $message = $this->aiUploadImage($photo, $fixed);
		if(stripos($message, 'Угадано') !== false) {
			$this->sendMessage($message, ['reply' => true]);
		}
	}

    public function instaDownload($message) {
        $urls = $this->extractUrls($message);
        foreach ($urls as $url) {
            $instagram = new Instagram($url);
            $meta = $instagram->getMeta();
            if (!empty($meta['success']) && $meta['success'] != 1) {
                $this->sendMessage($meta['message'] ?? 'Failed to fetch Instagram data', ['reply' => true]);
                continue;
            }
            if (stripos($url, '/p/') !== false) {
                $images = $instagram->downloadImages();
                if($images){
                    $this->sendImage($images, ['reply' => true, 'caption' => StringsHelper::removeHashtags($meta['title'] ?? '')]);
                }
            } else {
                $video = $instagram->download();
                if (is_array($video) && !empty($video['error'])) {
                    $this->sendMessage($video['error'], ['reply' => true]);
                    continue;
                } else if (empty($video) || !is_string($video)) {
                    $this->sendMessage('Unknown error', ['reply' => true]);
                    continue;
                }
                try {
                    $dimensions = $instagram->getVideoDimensions($video);
                } catch (\Throwable $e) {
                    $this->sendMessage($e->getMessage() ?: 'Failed to analyze video', ['reply' => true]);
                    continue;
                }
                $this->sendVideo($video, [
                    'reply' => true,
                    'caption' => StringsHelper::removeHashtags($meta['title'] ?? ''),
                    'supports_streaming' => 'true',
                    'width'  => (string)$dimensions['width'],
                    'height' => (string)$dimensions['height'],
                    'duration' => (string)$dimensions['duration'],
                ]);
            }
        }
    }
    public function spotifyDownload($message) {
        $urls = $this->extractUrls($message);

        foreach ($urls as $url) {
            $spotify = new Spotify($url);
            $meta = $spotify->getMeta();
            if($meta['success'] != 1) {
                $this->sendMessage($meta['message'], ['reply' => true]);
            } else {
                $track = $spotify->download();
                if ($track) {
                    $this->sendAudio($track, [
                        'reply' => true,
                        'title' => $meta['data']['title'],
                        'performer' => $meta['data']['artists'],
                        'duration' => $meta['data']['duration'],
                    ]);
                }
            }
        }
    }

    public function escapeMarkdownV2($text) {
        $special_chars = ['_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!'];

        // Экранируем каждый спецсимвол, добавляя перед ним обратный слеш \
        foreach ($special_chars as $char) {
            $text = str_replace($char, '\\' . $char, $text);
        }

        return $text;
    }

    private function extractUrls($text) {
        // Регулярное выражение для поиска URL
        $pattern = '/\bhttps?:\/\/[^\s]+/i';

        // Используем preg_match_all для поиска всех URL в тексте
        preg_match_all($pattern, $text, $matches);

        // Возвращаем найденные URL
        return $matches[0] ?? [];
    }

    public function chatRestriction($reply = true): bool {
        if($this->chatId != -1009000000004 && !in_array($this->chatId, $this->adminIds)) {
            $reply ?? $this->sendMessage('This function is available only in the @babymetalchat', ['reply' => true]);
            return true;
        }
        return false;
    }

	// Vorlage für eine Funktion
	/*        public function function_template($Param) {
				if ($this->CheckPermissions('template')) {
					if (isset($Param[0])) {
						$Username = trim(implode('_', $Param), '"');
					} else {
						$Username = $this->IncomingMessage->Data["message"]["from"]["username"];
					}
					$this->sendMessage('template für '.$Username);
				}
			}
	*/

} // class bot
