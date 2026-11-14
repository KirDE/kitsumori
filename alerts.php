<?php

namespace kirde\KobametalBot;


require_once __DIR__.'/BotAlerts.php';

require __DIR__.'/vendor/autoload.php';

echo "<pre>";

if (isset($_GET['alert'])) {
    $alerts = new BotAlerts();
    $alerts->processAlert();
}
