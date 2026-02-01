<?php

namespace kirde\KobametalBot;


include 'BotAlerts.php';

require 'vendor/autoload.php';

echo "<pre>";

if (isset($_GET['alert'])) {
    $alerts = new BotAlerts();
    $alerts->processAlert();
}
