<?php

// Unicode-Zeichen: http://apps.timwhitlock.info/emoji/tables/unicode


date_default_timezone_set('Europe/Berlin');
include('medoo.php');

set_time_limit (60);

// " L O C A L   D A T A B A S E "
function l_db() {
    include('config.php');
	return new medoo([
		'database_type' => 'mysql',
		'database_name' => 'ingress_missions',
		'server' => 'localhost',
		'username' => $dbUser,
		'password' => $dbPass,
		'charset' => 'utf8',
		'port' => $dbPort,
		'prefix' => $dbPrefix,
		'option' => [
			PDO::ATTR_CASE => PDO::CASE_NATURAL
		]
	]);
}

// Klassenobjekt für Telegram-Bot
class Bot {
	const OFFLINE = false;

	public $Botname;
	public $BotApiToken;
	public $UrlBase;
	public $MessageId;
	public $ChatId;
	public $UserId;
	public $UserName;
	public $Settings = array();
	public $Functions = array('chat', 'settings', 'image', 'song', 'music', 'game');
	public $db;
	public $function;
	public $adminIds = ['810000015', '810000036'];
    public IncomingMessage $IncomingMessage;

    public function __construct($BotName, $BotApiToken) {
		$this->function = 'init';

		$this->Botname = '@' . $BotName;
		$this->BotApiToken = $BotApiToken;
		$this->UrlBase = 'https://api.telegram.org/bot' . $this->BotApiToken;
		$this->IncomingMessage = new incomingMessage($BotName);
		if(empty($this->IncomingMessage->Data["message"])) {
			return false;
		}

		$this->UserId = $this->IncomingMessage->Data["message"]["from"]["id"]; // Absender-ID
		$this->ChatId = $this->IncomingMessage->Data["message"]["chat"]["id"]; // Chat-Kanal-ID
		$this->MessageId = $this->IncomingMessage->Data["message"]["message_id"]; // Message ID
		if (isset($this->IncomingMessage->Data["message"]["from"]["username"])) {
			$this->UserName = $this->IncomingMessage->Data["message"]["from"]["username"]; // Username
		} else {
			$this->UserName = '';
		}
		if($this::OFFLINE) {
			$this->sendMessage('Bot is offline due to Database maintenance. Please check again soon.');
			exit;
		}

		$this->db = l_db();
		//check if message exists
		if(!$this->db->has("bot_messages",
            ["AND"=>[
                "bot_name"=>$this->Botname,
                "chat_id"=>$this->IncomingMessage->Data['message']['chat']['id'],
                "message_id"=>$this->IncomingMessage->Data['message']['message_id']
            ]])) {
			$this->db->insert("bot_messages", [
				"bot_name"=>$this->Botname,
				"message_id"=>$this->IncomingMessage->Data['message']['message_id'],
				"user_id"=>$this->IncomingMessage->Data['message']['from']['id'],
				"chat_id"=>$this->IncomingMessage->Data['message']['chat']['id'],
				"message"=>(empty($this->IncomingMessage->Data['message']['text']) ? "" : $this->IncomingMessage->Data['message']['text']),
			]);

		} else {
			//wir hatten schon diese nachricht, einfach abbrechen
			exit;
		}



		$this->Settings = $this->getSettings($this->UserId); // Berechtigungen des Absenders ermitteln

		$this->register(); // Benutzer registrieren

		$this->log($this->IncomingMessage->DataString); // Loggen der von Telegram übermittelten json-daten.

		$this->Work(); // Let the baby dance!
        return true;
	}


	// Der User-Datensatz wird angelegt bzw. aktualisiert.
	public function register() {

		// Datensatz wird nur beachtet, sofern ein Benutzername angegeben wurde.
		if (isset($this->IncomingMessage->Data["message"]["from"])) {

			// Datensatz anlegen, sofern nicht vorhanden, ansonsten aktualisieren
			if(!$this->db->has("bot_users", ["AND"=>["bot_name"=>$this->Botname, "user_id"=>$this->IncomingMessage->Data["message"]["from"]["id"]]])) {

				// Benutzerdatensatz anlegen
				$this->db->insert("bot_users", [
					"bot_name"=>$this->Botname,
					"user_id"=>$this->IncomingMessage->Data["message"]["from"]["id"],
					"user_first_name"=>$this->IncomingMessage->Data["message"]["from"]["first_name"] ?: '',
					"user_last_name"=>(isset($this->IncomingMessage->Data["message"]["from"]["last_name"])? $this->IncomingMessage->Data["message"]["from"]["last_name"] : ''),
					"user_username"=>(empty($this->IncomingMessage->Data["message"]["from"]["username"]) ? null : $this->IncomingMessage->Data["message"]["from"]["username"]),
					"#reg_date"=>"NOW()"
				]);
				$this->sendMessage("New User: ".
					$this->IncomingMessage->Data["message"]["from"]["username"].
					"(".($this->IncomingMessage->Data["message"]["from"]["first_name"]?:'')." ".
					(!empty($this->IncomingMessage->Data["message"]["from"]["last_name"])? $this->IncomingMessage->Data["message"]["from"]["last_name"] :''). ")" .
					"\n/settings_query_user_".
					$this->IncomingMessage->Data["message"]["from"]["id"]
					, ['chatId'=>810000036]);

			} else {

				// Datensatz aktualisieren
				$this->db->update("bot_users", [
					"user_first_name"=>$this->IncomingMessage->Data["message"]["from"]["first_name"],
					"user_last_name"=>isset($this->IncomingMessage->Data["message"]["from"]["last_name"])? $this->IncomingMessage->Data["message"]["from"]["last_name"] : '',
					"user_username"=>isset($this->IncomingMessage->Data["message"]["from"]["username"])? $this->IncomingMessage->Data["message"]["from"]["username"] : '',
				], [
						"AND"=>["bot_name"=>$this->Botname, "user_id"=>$this->IncomingMessage->Data["message"]["from"]["id"]]
					]
				);

			}
		}
	}


	// Kommandohandling
	public function work() {

		if ($this->IncomingMessage->Type == 'TEXT' || $this->IncomingMessage->Type == 'bot_command') {
			$TextLine = $this->IncomingMessage->Data['message']['text'];
			if (substr($TextLine, 0, 1) == '/') {

				$TextLine = str_ireplace($this->Botname, "", $TextLine);
				// Kommando und Parameter trennen. Parameter in Array
				// Parameter können auch mit '_' an das Kommando gehängt werden.
				$Param = array();
				if (strpos($TextLine, ' ') === FALSE) {
					$TempArray = explode('_', $TextLine, 2);
					$Cmd = $TempArray[0];
					if (isset($TempArray[1])) {
						$Param = explode('_', $TempArray[1], 3); // Bei verketteten Parametern fix 3 Stück, um Usernamen mit '_' zu unterstützen.
					}
				} else {
					$TempArray = explode(' ', $TextLine, 2);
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
					case '/q';
						$this->function = 'chat';
						$this->function_chat($Param);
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

					case '/song';
						$this->function = 'song';
						$this->function_song($Param);
						break;

					/*case '/music';
					case '/m';
						$this->function = 'music';
						$this->function_song_file($Param);
						break;*/

					case '/game';
						$this->function = 'game';
						$this->function_game();
						break;

					case '/game_secret';
						$this->function = 'game_secret';
						$this->function_game_secret($Param);
						break;

					default;
//                            $this->sendMessage($this->IncomingMessage->Data['message']['text']);
				}
			} else {
                if($this->IncomingMessage->Data["message"]["from"]["id"] == 810000036) {
                    //TODO: debugging
                }
                //mat check
                $this->chatCheck($TextLine);
                //instagram check
                if(stripos($TextLine, 'instagram') !== FALSE || stripos($TextLine, 'youtu') !== FALSE) {
                    $this->instaDownload($TextLine);
                }
                //spotify check
                if(stripos($TextLine, 'spotify') !== FALSE) {
                    $this->spotifyDownload($TextLine);
                }
                //chat message content detection
                if (stripos($TextLine, "🧠🧠🧠") !== FALSE
                    && in_array(5431817050165102289, $this->IncomingMessage->CustomEmojis)
                    && in_array(5429364799932743953, $this->IncomingMessage->CustomEmojis)
                    && in_array(5429159122538874556, $this->IncomingMessage->CustomEmojis))
                {
                    $this->function = 'chat';
                    $this->function_chat(explode(' ', 'коротко поблагодари за личную похвалу, как это сделал бы Коба'));
                } else if (stripos($TextLine, "🧠🧠") !== FALSE
                    && in_array(5431817050165102289, $this->IncomingMessage->CustomEmojis)
                    && in_array(5429159122538874556, $this->IncomingMessage->CustomEmojis)) {
                    $this->function = 'chat';
                    $this->function_chat(explode(' ', 'коротко обидься на личное оскорбление, как это сделал бы Коба'));
                }

            }
		} else if(isset($this->IncomingMessage->Data['message']['photo'])) {
			if($this->get_state('game') == 'running') {
				$photo = $this->getPhoto($this->IncomingMessage->Data['message']['photo']);
				$this->gameCompare($photo);
				$this->log($this->IncomingMessage->Data);
			}
		} else if( isset($this->IncomingMessage->Data['message']['new_chat_members'])) {
			$new_members = $this->IncomingMessage->Data['message']['new_chat_members'];
			foreach ($new_members as $new_member) {
				$first_name = $new_member['first_name'];
				$username = isset($new_member['username']) ? '@' . $new_member['username'] : '';
				$mention = empty($username) ? "<a href='tg://user?id=" . $new_member['id'] . "'>" . htmlspecialchars($first_name) . "</a>" : $username;
				$this->sendMessage("Привет и добро пожаловать, кицуне " . $mention . ". Какая твоя любимая песня BABYMETAL? ");
			}
			$this->log($this->IncomingMessage->Data);
		} else {
			$this->log($this->IncomingMessage->Data);
		}

	}

	private function getPhoto($photos) {
		// Берем последнюю фотографию, которая обычно самая большая по разрешению
		$file_id = end($photos)['file_id'];

		// Получаем информацию о файле
		$file_path = $this->getFilePath($file_id);

		if ($file_path) {
			// Ссылка для скачивания файла
			$file_url = 'https://api.telegram.org/file/bot' . $this->BotApiToken . '/' . $file_path;

			// Локальный путь для сохранения файла
			$local_file_path = 'images/' . basename($file_path);
			// Скачиваем файл и сохраняем на сервере
			$file = file_get_contents($file_url);
			file_put_contents($local_file_path, $file);
			return $file;
		}
        return false;
	}

	private function getFilePath($file_id) {
		// Функция для получения пути файла
		$url = $this->UrlBase . '/getFile?file_id=' . $file_id;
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
					"bot_name"=>$this->Botname,
					"user_id"=>$UserId,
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
					"bot_name"=>$this->Botname,
					"user_id"=>$UserId,
					"setting"=>"settings",
					"value"=>$Settings_encoded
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
			if (array_search($Key, $this->Functions, TRUE) === FALSE) {
				unset($Settings[$Key]);
			}
		}

		// Noch nicht definierte Funktionen als deaktiviert markieren.
		foreach ($this->Functions as $Function) {
			if (!isset($Settings[$Function])) {
				$Settings[$Function] = 0;
			}
		}

		$Settings_encoded = base64_encode(gzdeflate(json_encode($Settings), 9));

		$this->db->update("bot_settings", [
			"value"=>$Settings_encoded
		], [
				"AND"=>[
					"setting"=>"settings",
					"bot_name"=>$this->Botname,
					"user_id"=>$UserId
				]
			]
		);

		return $Settings;
	}


	// UserId zu UserNamen aus DB lesen Basis ist bot_users
	public function getUserId($UserName) {

		$GetUserId = FALSE;

		$result = $this->db->get("bot_users", [
			"user_id"
		], [
				"AND"=>[
					"bot_name"=>$this->Botname,
					"user_username"=>$UserName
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
		$message = "";
        $text = explode(' ', $text);
		foreach ($text as $word) {
			if((strlen($message) + strlen($word) + 1) < 4096 ) {
				$message .= " " . $word;
			} else {
				$messages[] = $message;
				$message = $word;
			}
		}
		$messages[] = $message;
		//$messages = str_split($text_ecoded, 4096);

		if(empty($param['chatId'])) {
			$chatId = $this->ChatId;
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
				if(!empty($param['reply'])) {
                    $post_string["reply_to_message_id"] = $this->MessageId;
				}
				//$url = $UrlBase.'/sendmessage?&parse_mode=html&chat_id='.$chatId.'&text='.urlencode($text);
				$url = $this->UrlBase."/sendMessage";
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
		if($this->db->error()) {
			$this->log($this->db->error());
		}
	}

    public function sendDocument($path, $param = []) {
        $post = array('chat_id' => $this->ChatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->MessageId;
        }
        $post['document'] = new CurlFile($path);
        $url = $this->UrlBase."/sendDocument";
        $this->send($url, $post);
    }

    public function sendPhoto($path, $param = []) {
        $post = array('chat_id' => $this->ChatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->MessageId;
        }
        $post['photo'] = new CurlFile($path);
        $url = $this->UrlBase."/sendPhoto";
        $this->send($url, $post);
    }

    public function sendVideo($video, $param = []) {
        $post = array('chat_id' => $this->ChatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->MessageId;
        }
        if(!empty($param['caption'])) {
            $post['caption'] = $param['caption'];
        }
        if (filter_var($video, FILTER_VALIDATE_URL)) {
            $post['video'] = $video;
            $this->log($post);
        } else {
            $post['video'] = new CurlFile($video);
        }

        $url = $this->UrlBase."/sendVideo";
        $this->send($url, $post);
    }
    public function sendAudio($audio, $param = []) {
        $post = array('chat_id' => $this->ChatId);
        if(!empty($param['reply'])) {
            $post['reply_to_message_id'] = $this->MessageId;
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

        $url = $this->UrlBase."/sendAudio";
        $this->send($url, $post);
    }


	// Bot-Aktivität protokollieren
	public function log($text) {
		error_log('log!');
		$filename = "logs/log_" . date("Y-m") . ".txt";
		$text = is_array($text) ? print_r($text, true) : $text;
		$log = date("Y-m-d H:i:s") . ';' . $this->UserId . ';' . $this->UserName . ';' . $this->function . ';' . $text . "\n";
		file_put_contents($filename, $log, FILE_APPEND);
	}


	// Bot-Berechtigungen anpassen
	// Diese Funktion lässt sich nur mit der Berechtigungn 'admin' ausführen
	// Als Notfall ist UserId 810000015 hardcoded admin.
	public function function_settings($Param) {

		if ($this->checkPermissions('admin') or in_array($this->IncomingMessage->Data["message"]["from"]["id"], $this->adminIds)) {

			switch ($Param[0]) {
				case 'allow';

					$Function = $Param[1];
					$UserId = $Param[2];
					if ($UserId !== FALSE) {
						$Settings = $this->getSettings($UserId);
						$Settings[$Function] = 1;
						$this->updateSettings($UserId, $Settings);
						$this->log('modify permissions: ' . $this->UserName . ' - ' . $Function. ' - ' . 'allow');
						$this->sendMessage('Die Berechtigungen für '.$this->UserName.' auf Funktion ' . $Function . ' wurden gewährt.', ['nohtml'=>1]);
						$this->function_settings(['query', 'user', $this->UserName]);
					}

					break;
				case 'deny';

					// Berechtigungen entziehen

					$Function = $Param[1];
					$UserName = $Param[2];
					$UserId = $this->getUserId($UserName);
					if ($UserId !== FALSE) {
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
								if ($UserId !== FALSE) {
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
										"bot_name"=>$this->Botname,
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
								if (array_search($Function, $this->Functions, TRUE) !== FALSE) {
									$db = l_db();
									$result = $this->db->select("bot_users", [
										"user_id",
										"user_username"
									],
										[
											"bot_name"=>$this->Botname,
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
									foreach ($this->Functions as $Function) {
										$Message .= "/settings_query_permissions_" . $Function . "\n";
									}
									$this->sendMessage($Message);
								}

							} else {
								$Message = "Berechtigungen nach Funktion\n\n";
								foreach ($this->Functions as $Function) {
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


	// Prüfen, ob die Berechtigungen für eine betimmte Funktion vorhanden sind.
	public function checkPermissions($Function) {
		$PermissionSet = FALSE;
		if (isset($this->Settings[$Function])) {
			if ($this->Settings[$Function] == 1) {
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
		if(!$this->db->has("bot_settings", ["AND"=>["bot_name"=>$this->Botname, "user_id"=>$this->UserId, "setting"=>$setting]])) {
			$this->db->insert("bot_settings", ["bot_name"=>$this->Botname, "user_id"=>$this->UserId, "setting"=>$setting, "value"=>$value]);
		} else {
			$this->db->update("bot_settings", ["value"=>$value], ["AND"=>["bot_name"=>$this->Botname, "user_id"=>$this->UserId, "setting"=>$setting]]);
		}
	}

	public function get_setting($setting) {
		$value = $this->db->get("bot_settings", "value", ["AND"=>["bot_name"=>$this->Botname, "user_id"=>$this->UserId, "setting"=>$setting]]);
		if($value) {
			return $value;
		} else {
			return false;
		}
	}
	public function remove_setting($setting) {
		$this->db->delete("bot_settings", ["AND"=>["bot_name"=>$this->Botname, "user_id"=>$this->UserId, "setting"=>$setting]]);
	}
	public function set_state($state, $value) {
		if(!$this->db->has("bot_state", ["AND"=>["bot_name"=>$this->Botname, "state"=>$state]])) {
			$this->db->insert("bot_state", ["bot_name"=>$this->Botname, "state"=>$state, "value"=>$value]);
		} else {
			$this->db->update("bot_state", ["value"=>$value], ["AND"=>["bot_name"=>$this->Botname, "state"=>$state]]);
		}
	}

	public function get_state($state) {
		$value = $this->db->get("bot_state", "value", ["AND"=>["bot_name"=>$this->Botname, "state"=>$state]]);
		if($value) {
			return $value;
		} else {
			return false;
		}
	}

	public function function_chat($Param) {
		if(!count($Param)) {
            $Param = explode(' ', 'поворчи, как это сделал бы коба');
        }
        include 'ChatGPT.php';
        $fixed = 'Ты одна из участниц группы BABYMETAL или MOMO-Metal или Коба-метал. 
        Не упоминай об этом и не предлагай помочь как ИИ. Не здоровайся. 
        Отвечай на том же языке, как к тебе обращаются. 
        Старайся отвечать только на поставленный вопрос правдоподобно и реалистично, не упоминая что ты ИИ. 
        Если вопрос слишком технический или вне сферы знаний BABYMETAL, то отшутись. 
        Подписывай сообщение именем того, кто отвечал.';
        $message = ChatGPT::query(implode(' ', $Param), $fixed);
		$this->sendMessage($message, ['reply' => true]);
	}
	public function function_image($Param) {
        $request = count($Param) ? implode(' ', $Param) : 'Случайная картинка о BABYMETAL';
        include 'ChatGPT.php';
        $fixed = 'Create a prompt for DALL-E 3 for the image somehow related to BABYMETAL taking in count user request. Output only prompt without any additional text.';
        $prompt = ChatGPT::query($request, $fixed);
        $imageUrl = ChatGPT::imageCreate($prompt);
        $image = file_get_contents($imageUrl);
        $localPath = 'images/' . basename($imageUrl).'.png';
        file_put_contents($localPath, $image);
		$this->sendPhoto($localPath, ['reply' => true]);
	}

    public function function_summary() {
        $replyToMessage = empty($this->IncomingMessage->Data['message']['reply_to_message']['message_id'])? null : $this->IncomingMessage->Data['message']['reply_to_message']['message_id'];
        if ($replyToMessage) {
            $messages = $this->db->select("bot_messages", [
                "[>]bot_users" => [
                    "user_id" => "user_id",
                    "bot_name" => "bot_name"
                ]
            ], "*", [
                "AND" => [
                    "bot_messages.bot_name" => $this->Botname,
                    "bot_messages.chat_id" => $this->ChatId,
                    "bot_messages.message_id[>=]" => $replyToMessage,
                    "bot_messages.message[!~]" => "/%"
                ]
            ]);
        } else {
            $messages = $this->db->select("bot_messages", [
                "[>]bot_users" => [
                    "user_id" => "user_id",
                    "bot_name" => "bot_name"
                ]
            ], "*", [
                "AND" => [
                    "bot_messages.bot_name" => $this->Botname,
                    "bot_messages.chat_id" => $this->ChatId,
                    "bot_messages.message[!~]" => "/%"
                ],
                "ORDER" => ["bot_messages.message_id" => "DESC"],
                "LIMIT" => 100
            ]);
        }
        if ($messages) {
            $formattedMessages = [];

            foreach ($messages as $message) {
                $username = $message['user_username'] ?: trim($message['user_first_name'] . ' ' . $message['user_last_name']);
                $formattedMessages[] = $username . ': ' . $message['message'];
            }
            include 'ChatGPT.php';
            $fixed = 'Here is a chat snippet. Create a summary of this conversation in the language, used in the chat';
            $summary = ChatGPT::query(implode("\n", $formattedMessages), $fixed);
            $this->sendMessage($summary, ['reply' => true]);
        } else {
            $this->sendMessage('No messages for summary found', ['reply' => true]);
        }
    }

    public function function_song($Param) {
        include 'BabymetalSongs.php';
        $message = BabymetalSongs::songName();
        $this->sendMessage($message, ['reply' => true]);
    }
    public function function_song_file($Param) {
        include 'BabymetalSongs.php';
        include 'Helpers/Music.php';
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
            $track = ChatGPT::query($request, $fixed);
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
		include 'ChatGPT.php';
		$gameSecret = $this->get_state('game_secret');
		$fixed = 'Какая песня BABYMETAL играет на этом скриншоте. Только название песни, никакого сопроводительного текста. Если название совпадёт с "' . $gameSecret . '". напиши "Угадано! <название песни>"' ;
		$message = ChatGPT::uploadImage($photo, $fixed);
		if(stripos($message, 'Угадано') !== false) {
			$this->sendMessage($message, ['reply' => true]);
		}
	}

    public function chatCheck($message) {
        $pattern = '#(?<![а-яё])(?:(?:(?:у|[нз]а|(?:хитро|не)?вз?[ыьъ]|с[ьъ]|(?:и|ра)[зс]ъ?|(?:о[тб]|п[оа]д)[ьъ]?|(?:\S(?=[а-яё]))+?[оаеи-])-?)?(?:[её](?:б(?!о[рй]|рач)|п[уа](?:ц|тс))|и[пб][ае][тцд][ьъ]).*?|(?:(?:н[иеа]|(?:ра|и)[зс]|[зд]?[ао](?:т|дн[оа])?|с(?:м[еи])?|а[пб]ч|в[ъы]?|пр[еи])-?)?ху(?:[яйиеёю]|л+и(?!ган)).*?|бл(?:[эя]|еа?)(?:[дт][ьъ]?)?|сука|(?:(?:у|[нз]а|(?:хитро|не)?вз?[ыьъ]|с[ьъ]|(?:и|ра)[зс]ъ?|(?:о[тб]|п[оа]д)[ьъ]?|пр[еи])-?)?г[ао]ндон[а-яё]*|\S*?(?:п(?:[иеё]зд|ид[аое]?р|ед(?:р(?!о)|[аое]р|ик)|охую)|бля(?:[дбц]|тс)|[ое]ху[яйиеё]|хуйн).*?|(?:о[тб]?|про|на|вы)?м(?:анд(?:[ауеыи](?:л(?:и[сзщ])?[ауеиы])?|ой|[ао]в.*?|юк(?:ов|[ауи])?|е[нт]ь|ища)|уд(?:[яаиое].+?|е?н(?:[ьюия]|ей))|[ао]л[ао]ф[ьъ](?:[яиюе]|[еёо]й))|елд[ауые].*?|ля[тд]ь|(?:[нз]а|по)х)(?![а-яё])#ui';
        if(preg_match($pattern, $message)) {
            $phrases = [
                "Обнаружено грубое выражение\\!",
                "В тексте найдена нецензурная лексика\\!",
                "Засекли мат\\!",
                "Выявлено нецензурное слово\\!",
                "Найдено грубое слово\\!",
                "Матное выражение обнаружено\\!",
                "Нецензурная лексика зафиксирована\\!",
                "Грубое слово выявлено\\!",
                "Найдено запрещённое выражение\\!",
                "В тексте обнаружен мат\\!"
            ];
            $phrases2 = [
                "Пока я не сказал админам, исправь вот так:",
                "Исправь это, пока я не сообщил админам:",
                "Быстрее исправляй, пока админы не узнали:",
                "До того, как админы узнают, исправь это:",
                "Есть шанс исправить до того, как админы узнают:",
                "Исправь немедленно, пока админы не в курсе:",
                "Тебе лучше исправить это, пока я не сказал админам:",
                "Давай, пока админы не в курсе, исправляй это:",
                "Пока админы не узнали, сделай так, как нужно:",
                "У тебя есть время исправить до того, как я скажу админам:"
            ];
            include 'ChatGPT.php';
            $fixed = "Перепиши сообщение без мата. Если не возможно переписать, то напиши короткое милое предложение от певого лицаб описывающее себя";
            $fixedMessage = ChatGPT::query($message, $fixed);
            $this->sendMessage($phrases[array_rand($phrases)] . "\n" . $phrases2[array_rand($phrases)] . "\n||" . $this->escapeMarkdownV2($fixedMessage) . "||", ['reply' => true, 'parse_mode' => 'MarkdownV2']);
        }
    }

    public function instaDownload($message) {
        $urls = $this->extractUrls($message);
        include 'Instagram.php';

        foreach ($urls as $url) {
            $instagram = new Instagram($url);
            $meta = $instagram->getMeta();
            $video = $instagram->download();
            if($video){
                $this->sendVideo($video, ['reply' => true, 'caption' => $meta['title']]);
            }
        }
    }
    public function spotifyDownload($message) {
        $urls = $this->extractUrls($message);
        include 'Spotify.php';

        foreach ($urls as $url) {
            $spotify = new Spotify($url);
            $meta = $spotify->getMeta();
            $track = $spotify->download();
            if($track){
                $this->sendAudio($track, [
                    'reply' => true,
                    'title' => $meta['result']['title'],
                    'performer' => $meta['result']['artists'],
                    'duration' => $meta['result']['duration'],
                ]);
            }
        }
    }

    private function escapeMarkdownV2($text) {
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


// Eingehende Nachricht
class incomingMessage {
	public $DataString;
	public $Data = [];
	public $Type = '';
	public $BotName = '';
	public $CustomEmojis = [];

	public function __construct($BotName) {
		$this->BotName = $BotName;
		$this->DataString = file_get_contents("php://input");

		// Text
    // Historical private update omitted.
		error_log($this->DataString);
		$this->Data = json_decode($this->DataString, TRUE);

		if (isset($this->Data['message']['text'])) {
			$this->Data['message']['text'] = str_ireplace('@'.$this->BotName, '', $this->Data['message']['text']);
			$this->Type = 'TEXT';
		} else if (isset($this->Data['message']['location'])) {
			$this->Type = 'LOCATION';
		}
        if(!empty($this->Data['message']['entities'])) {
            foreach ($this->Data['message']['entities'] as $entity) {
                if(!empty($entity['custom_emoji_id'])) {
                    $this->CustomEmojis[] = $entity['custom_emoji_id'];
                }
            }
        }
	}

}