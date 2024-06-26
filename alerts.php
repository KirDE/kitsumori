<?php
date_default_timezone_set('Europe/Berlin');
include('medoo.php');
// " L O C A L   D A T A B A S E "
function l_db(){
    return new medoo([
		'database_type' => 'mysql',
		'database_name' => 'imsoft',
		'server' => '37.120.175.47',
		'username' => 'isomedia_db_u',
		'password' => 'REDACTED_DB_PASSWORD',
		'charset' => 'utf8',
		'port' => 3306,
		'prefix' => '',
		'option' => [
			PDO::ATTR_CASE => PDO::CASE_NATURAL
		]
	]);
}

	$BotApiToken = 'REDACTED_TELEGRAM_TOKEN';
	$UrlBase = 'https://api.telegram.org/bot'.$BotApiToken;

	$BotName = "@ExampleAlertBot";
	if(isset($_GET['alert'])) {
		$dbs = l_db();
		var_dump($_POST);
		$text = json_decode($_REQUEST['text']);
		var_dump($text);
		logMe($text);
		$alert_reciever = $dbs->select("bot_settings", "user_id", ["AND" => ["bot_name" => $BotName, "setting" => $_GET['alert'], "value"=>1]]);

		foreach ($alert_reciever as $reciever) {
			send(trim($text->text), ['nopreview' => 1, "chat_id" => $reciever]);
		}
		logMe($dbs->log());
	}
function send($text, $param = []) {
	global $UrlBase, $chatId;
	$param['tryCount'] = empty($param['tryCount']) ? 0 : $param['tryCount'];
	$chatId = !empty($param['chat_id']) ? $param['chat_id'] : 0;
	$post_string = empty($param['nohtml']) ? "parse_mode=html&" : "";
	$post_string .= "chat_id=".$chatId."&";
	$post_string .= "text=".urlencode($text);
	//$url = $UrlBase.'/sendmessage?&parse_mode=html&chat_id='.$chatId.'&text='.urlencode($text);
	$url = $UrlBase."/sendMessage";
	if(!empty($param['nopreview'])) $post_string .= "&disable_web_page_preview=1";
	if(!empty($param['reply_markup'])) $post_string .= "&reply_markup=".$param['reply_markup'];
	$ch = curl_init();
	curl_setopt ($ch, CURLOPT_URL, $url);
	curl_setopt ($ch, CURLOPT_CONNECTTIMEOUT, 5);
	curl_setopt ($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt ($ch, CURLOPT_POST, true);
	curl_setopt ($ch, CURLOPT_POSTFIELDS, $post_string);
	$contents = curl_exec($ch);
	//var_dump($contents);
	if(empty($contents)) {
		if($param['tryCount'] < 3) {
			sleep(10);
			$param['tryCount'] ++;
			send($text, $param);
		}
	}
	if (curl_errno($ch)) {

	} else {
		curl_close($ch);
	}
	logMe($contents, $chatId);
	return $contents;
}
	
	/*$fp = fopen("log.txt", "a");
	fwrite($fp, $dataString);
	fwrite($fp, print_r($dbs->log(), true));
	fclose($fp);*/
function logMe($text, $receiver = '') {
	$filename = "logs/log_" . date("Y-m") . ".txt";
	$text = is_object($text) ? (array) $text : $text;
	$text = is_array($text) ? print_r($text, true) : $text;
	$log = date("Y-m-d H:i:s") . ';' . $receiver . ';' . $text . "\n";
	file_put_contents($filename, $log, FILE_APPEND);
}
