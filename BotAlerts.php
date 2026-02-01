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
     * @var Bot Main bot instance
     */
    private Bot $bot;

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

    public function __construct()
    {
        $this->bot = new Bot(null, null, '{}');
        $this->bot->db = $this->bot->initDatabase();
        $this->dbs = $this->bot->db;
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
            foreach ($text as $textItem) {
                if (!empty($textItem)) {
                    $this->send(trim($textItem), ['nopreview' => $nopreview, "chat_id" => $receiver]);
                    usleep(100000); // 100ms delay between messages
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
        $sendParams = [
            'chatId' => $param['chat_id'] ?? null,
            'nopreview' => $param['nopreview'] ?? false,
        ];

        $this->bot->sendMessage($text, $sendParams);

        // Log the message
        $logFile = "logs/alerts_log_" . date("Y-m") . ".txt";
        $logMessage = date("Y-m-d H:i:s") . "; Alert: " . ($_GET['alert'] ?? 'unknown') . "; Chat: " . ($param['chat_id'] ?? 'N/A') . "; " . $text . "\n";
        file_put_contents($logFile, $logMessage, FILE_APPEND);
    }
}