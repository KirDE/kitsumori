<?php

namespace kirde\KobametalBot;


/**
 * Class BotAlerts
 * Handles alert processing and notification sending
 * 
 * @package kirde\KobametalBot
 */
class BotAlerts
{
    /**
     * @var Bot Main bot instance
     */
    private Bot $bot;

    /**
     * @var string|array Message text
     */
    private $text = '';
    private $alert = 'alert';
    private bool $deliveryFailed = false;
    private bool $deliveryStarted = false;

    public function __construct()
    {
        date_default_timezone_set('Europe/Berlin');
        $this->bot = new Bot(null, null, '{}');
        $this->bot->db = $this->bot->initDatabase();
    }

    /**
     * Process the alert based on the GET parameter
     */
    public function processAlert(): bool
    {
        $this->deliveryStarted = false;
        try {
            return $this->dispatchAlert();
        } catch (\Throwable $error) {
            if (!$this->deliveryStarted) { throw $error; }
            // Replaying the job could duplicate a completed send to an earlier recipient.
            error_log('alert_after_delivery_error=' . $error::class);
            return false;
        }
    }

    private function dispatchAlert(): bool
    {
        $this->deliveryFailed = false;
        if (isset($_GET['alert'])) {
            $nopreview = 1;
            if ($_GET['alert'] == 'hanabie') {
                $this->alert = 'hanabie';
                $this->handleHanabieAlert();
                $nopreview = 0;
            } elseif ($_GET['alert'] == 'hanabietest') {
                $this->alert = 'hanabietest';
                $this->handleHanabieAlert();
                $nopreview = 0;
            } elseif ($_GET['alert'] == 'eva') {
                $this->alert = 'eva';
                $this->handleEvaAlert();
                $nopreview = 0;
            } elseif ($_GET['alert'] == 'stats') {
                $this->alert = 'stats';
                $this->handleStatsAlert();
            } elseif ($_GET['alert'] == 'monthly_stats') {
                $this->alert = 'stats';
                $this->handleMonthlyStatsAlert();
            }  elseif ($_GET['alert'] == 'bmchat') {
                $this->alert = 'bmchat';
                $this->handleOtherAlert();
            } else {
                $this->handleOtherAlert();
            }

            $this->sendNotifications($nopreview);
        }
        return !$this->deliveryFailed;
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
     * Handle eva alerts specifically
     */
    private function handleEvaAlert()
    {
        $eva = new Eva($this->bot);
        $this->deliveryStarted = true;
        $this->deliveryFailed = !$eva->pickEva((int)(Helpers\RuntimeConfig::load()['alertChatId']??0));
    }

    /**
     * Handle stats alerts specifically
     */
    private function handleStatsAlert()
    {
        $stats = new Stats($this->bot);
        $this->text = $stats->generateTopMessage(24, (int)(Helpers\RuntimeConfig::load()['alertChatId']??0));
        $this->resetMuteCounters();
    }

    /**
     * Handle monthly stats alerts specifically
     */
    private function handleMonthlyStatsAlert()
    {
        $stats = new Stats($this->bot);
        $dateFrom = date('Y-m-d 00:00:00', strtotime('first day of last month'));
        $dateTo = date('Y-m-d 23:59:59', strtotime('last day of last month'));
        $this->text = $stats->generateTopMessage(0, (int)(Helpers\RuntimeConfig::load()['alertChatId']??0), $dateFrom, $dateTo);
    }

    /**
     * Reset all mute escalation counters in bot_state.
     */
    private function resetMuteCounters()
    {
        $this->bot->db->delete("bot_state", [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "state[~]" => 'mute_count_%'
            ]
        ]);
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
        $alert_receiver = $this->bot->db->select(
            "bot_settings",
            "user_id",
            ["AND" => [
                "bot_name" => $this->bot->botName,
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
            'expand' => $this->alert === 'stats',
        ];

        $this->deliveryStarted = true;
        $result = $this->bot->sendMessage($text, $sendParams);
        if (empty($result['ok'])) {
            $this->deliveryFailed = true;
            return $result;
        }

        // Log the message
        $logFile = Helpers\RuntimeConfig::path('logs',__DIR__.'/logs').'/alerts_log_' . date("Y-m") . ".txt";
        $logMessage = date("Y-m-d H:i:s") . "; Alert: " . ($_GET['alert'] ?? 'unknown') . "; Chat: " . ($param['chat_id'] ?? 'N/A') . "; " . $text . "\n";
        file_put_contents($logFile, $logMessage, FILE_APPEND);
        return $result;
    }
}
