<?php

namespace kirde\KobametalBot;

$config = include 'config.php';
include 'Bot.php';

require 'vendor/autoload.php';


print '<pre>';
new Bot();
print '</pre>';


if(!empty($_GET['test'])) {
    $message = '';

    new Bot($message, -1009000000002);
}