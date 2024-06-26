<?php
include 'config.php';

echo file_get_contents('https://api.telegram.org/bot'.$BotApiToken.'/setWebhook?url='.$botHost);
