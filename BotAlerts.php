<?php

namespace kirde\KobametalBot;

use PDO;
use Medoo\Medoo;

/**
 * Class BotAlerts
 * Handles alert processing and notification sending
 * 
 * @package kirde\KobametalBot
 */
class BotAlerts
{
    /**
     * @var Medoo Database connection
     */
    private $dbs;

    /**
     * @var string Telegram API URL
     */
    private $urlBase;

    /**
     * @var string Bot name
     */
    private $botName;

    /**
     * @var string Bot API token
     */
    private $botApiToken;

    /**
     * @var string|int Chat ID for sending messages
     */
    private $chatId;

    /**
     * @var string|array Message text
     */
    private $text = '';
    private $alert = 'alert';
    private $config;

    /**
     * Constructor
     * Initialize the class, set up database connection
     */
    public function __construct()
    {
        $this->config = include __DIR__ . '/config.php';

        $this->botName = '@' . ($this->config['botName'] ?? '');
        $this->botApiToken = $this->config['botApiToken'];
        $this->urlBase = 'https://api.telegram.org/bot' . $this->botApiToken;

        $this->dbs = $this->initDatabase();
    }

    /**
     * Create database connection
     * 
     * @return medoo Database connection
     */
    private function initDatabase()
    {
        return new Medoo([
            'type' => 'mysql',
            'database' => 'ingress_missions',
            'host' => '127.0.0.1',
            'username' => $this->config['dbUser'],
            'password' => $this->config['dbPass'],
            'charset' => 'utf8',
            'port' => $this->config['dbPort'],
            'prefix' => $this->config['dbPrefix'],
            'option' => [
                PDO::ATTR_CASE => PDO::CASE_NATURAL
            ]
        ]);
    }

    /**
     * Process the alert based on the GET parameter
     */
    public function processAlert()
    {
        if (isset($_GET['alert'])) {
            $nopreview = 1;

            if ($_GET['alert'] == 'hanabie') {
                $this->alert = 'hanabie';
                $this->handleHanabieAlert();
                $nopreview = 0;
            }
            if ($_GET['alert'] == 'hanabietest') {
                $this->alert = 'hanabietest';
                $this->handleHanabieAlert();
                $nopreview = 0;
            } else {
                $this->handleOtherAlert();
            }

            $this->sendNotifications($nopreview);
        }
    }

    /**
     * Handle Hanabie alerts specifically
     */
    private function handleHanabieAlert()
    {
        $hanabie = new Hanabie();
        $newProducts = $hanabie->checkForNewProducts();

        if (!empty($newProducts)) {
            $this->text = $hanabie->getNotificationMessage();
        }
    }

    /**
     * Handle other types of alerts
     */
    private function handleOtherAlert()
    {
        var_dump($_REQUEST);
        $this->text = $_REQUEST['text'];
        var_dump($this->text);
    }

    /**
     * Send notifications to all subscribers
     * 
     * @param int $nopreview Whether to disable link previews
     */
    private function sendNotifications($nopreview)
    {
        $alert_receiver = $this->dbs->select(
            "bot_settings",
            "user_id",
            ["AND" => [
                "bot_name" => $this->botName,
                "setting" => $this->alert,
                "value" => 1
            ]]
        );

        foreach ($alert_receiver as $receiver) {

            $text = array_filter(is_array($this->text) ? $this->text : [$this->text]);
            var_dump($text);
            foreach ($text as $textItem) {
                if (!empty($textItem)) {

                    var_dump($textItem);
                    $this->send(trim($textItem), ['nopreview' => $nopreview, "chat_id" => $receiver]);
                    usleep(200000);
                }
            }
        }
    }

    /**
     * Send message via Telegram API
     * 
     * @param string $text Message text
     * @param array $param Additional parameters
     */
    public function send($text, $param = [])
    {
        if (!empty($param['chat_id'])) {
            $this->chatId = $param['chat_id'];
        }

        $url = $this->urlBase . '/sendmessage?&parse_mode=html&chat_id=' . $this->chatId . '&text=' . urlencode($text);

        if (!empty($param['nopreview'])) {
            $url .= "&disable_web_page_preview=1";
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $contents = curl_exec($ch);

        if (curl_errno($ch)) {
            $contents = '';
        } else {
            curl_close($ch);
        }

        // Log the message
        $logFile = "logs/alerts_log_" . date("Y-m") . ".txt";
        $logMessage = date("Y-m-d H:i:s") . "; Alert: " . ($_GET['alert'] ?? 'unknown') . "; " . $text . "\n";
        file_put_contents($logFile, $logMessage, FILE_APPEND);
    }
}