<?php
include 'config.php';
include 'Bot.php';

print '<pre>';
new Bot($Botname, $BotApiToken);
print '</pre>';
