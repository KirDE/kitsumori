<?php
$config = include 'config.php';

echo file_get_contents('https://api.telegram.org/bot'.$config['botApiToken'].'/setWebhook?url='.$config['botHost'].'&allowed_updates=["message","edited_message","channel_post","edited_channel_post","inline_query","chosen_inline_result","callback_query","my_chat_member","chat_member","chat_join_request","message_reaction"]');
