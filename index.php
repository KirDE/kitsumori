<?php

namespace kirde\KobametalBot;

include 'config.php';
include 'Bot.php';

require 'vendor/autoload.php';

print '<pre>';
new Bot($Botname, $BotApiToken);
print '</pre>';
