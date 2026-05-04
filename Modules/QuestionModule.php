<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class QuestionModule extends Module
{

    public function getName(): string
    {
        return 'question';
    }

    public function getCommands(): array
    {
        return ['/question', '/q'];
    }

    public function getDescription(): string
    {
        return 'Задать вопрос BABYMETAL.';
    }
    public function shouldHandle(IncomingMessage $message): bool
    {
        $text = trim($message->data['message']['text'] ?? $message->data['message']['caption'] ?? '');
        if ($text !== '' && substr($text, 0, 1) === '/') {
            return false;
        }

        $replyToId = $message->data['message']['reply_to_message']['message_id'] ?? null;
        if ($replyToId) {
            return $this->bot->db->has('bot_ai_dialogs', [
                'AND' => [
                    'bot_name' => $this->bot->botName,
                    'chat_id' => $message->data['message']['chat']['id'],
                    'message_id' => $replyToId,
                    'role' => 'assistant'
                ]
            ]);
        }
        return false;
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $reply = $message->data['message']['reply_to_message'] ?? null;
        $replyToMessageId = $reply['message_id'] ?? null;
        $chatId = $message->data['message']['chat']['id'];
        $myMessageId = $message->data['message']['message_id'];
        $context = '';
        $photoId = null;
        $replyTarget = $myMessageId;
        $isPassiveDialog = false;

        if ($reply) {
            if (!empty($reply['text'])) {
                $context = $reply['text'];
            } elseif (!empty($reply['caption'])) {
                $context = $reply['caption'];
            }
            
            if (isset($reply['photo']) && is_array($reply['photo'])) {
                $photos = $reply['photo'];
                $best = end($photos);
                $photoId = $best['file_id'] ?? null;
            } elseif (isset($reply['document']) && strpos($reply['document']['mime_type'] ?? '', 'image') !== false) {
                $photoId = $reply['document']['file_id'];
            }
        }
        
        if (empty($params)) {
             $text = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
             $parts = explode(' ', $text);
             if (!empty($parts[0]) && in_array(strtolower($parts[0]), $this->getCommands())) {
                 array_shift($parts);
                 $params = $parts;
             } elseif ($this->shouldHandle($message)) {
                 $params = $parts;
                 $isPassiveDialog = true;
             }
             
             if (empty($params) || (count($params) === 1 && trim($params[0]) === '')) {
                 if (!empty($context) && !$this->bot->db->has('bot_ai_dialogs', ['AND' => ['bot_name' => $this->bot->botName, 'chat_id' => $chatId, 'message_id' => $replyToMessageId]])) {
                     $params = [$context];
                     $context = '';
                     $replyTarget = $replyToMessageId; 
                 } else {
                     $params = explode(' ', 'поворчи, как это сделал бы коба');
                 }
             }
        }

        $dialogHistory = '';
        if ($replyToMessageId) {
            $recentDialogs = $this->bot->db->select('bot_ai_dialogs', '*', [
                'AND' => [
                    'bot_name' => $this->bot->botName,
                    'chat_id' => $chatId,
                    'message_id[<=]' => $replyToMessageId
                ],
                'ORDER' => ['message_id' => 'DESC'],
                'LIMIT' => 60
            ]);

            $dialogMap = [];
            if (is_array($recentDialogs)) {
                foreach ($recentDialogs as $row) {
                    $dialogMap[$row['message_id']] = $row;
                }
            }

            $currentReplyToId = $replyToMessageId;
            $dialogs = [];
            
            while ($currentReplyToId && isset($dialogMap[$currentReplyToId]) && count($dialogs) < 50) {
                $row = $dialogMap[$currentReplyToId];
                array_unshift($dialogs, $row);
                $currentReplyToId = $row['reply_to_message_id'] ?? null;
            }
            
            if (!empty($dialogs)) {
                $context = '';
                $dialogHistory = "Dialogue history:\n";
                foreach ($dialogs as $dlg) {
                    $prefix = $dlg['role'] == 'user' ? 'User' : 'You';
                    $dialogHistory .= $prefix . ": " . $dlg['content'] . "\n\n";
                }
            }
        }

        $rawQuery = implode(' ', $params);

        // Insert user query
        $this->bot->db->insert('bot_ai_dialogs', [
            'bot_name' => $this->bot->botName,
            'chat_id' => $chatId,
            'message_id' => $myMessageId,
            'reply_to_message_id' => $replyToMessageId,
            'role' => 'user',
            'content' => $rawQuery
        ]);

        $fixed = 'Ты одна из участниц группы BABYMETAL (SU-metal, Moa-metal, MOMO-metal, Yui-metal) или их продюсер Коба-метал. 
        Не упоминай об этом и не предлагай помочь как ИИ. Не здоровайся. 
        Отвечай на том же языке, как к тебе обращаются. 
        Старайся отвечать только на поставленный вопрос правдоподобно и реалистично, не упоминая, что ты ИИ. 
        Старайся не предлагать follow-up-actions, кроме случаев, если это необходимо для ответа. 
        Если вопрос слишком технический или вне сферы возможных знаний BABYMETAL, то отшутись. 
        Если тебя просят что-то написать, то не пиши, если это не соответствует ценностям и знаниям той персоны, от кого отвечаешь. 
        Старайся не употреблять ненормативную лексику.
        Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.
        Подписывай сообщение именем того, кто отвечал.';

        if ($isPassiveDialog) {
            $fixed .= "\nЭто продолжение диалога в групповом чате. Если сообщение пользователя не адресовано тебе (например, пользователи общаются между собой, комментируют твой ответ друг другу, или обсуждают что-то не связанное с тобой), ответь ровно одним словом: [SKIP]. Отвечай только если к тебе явно обращаются или задают вопрос.";
        }
        
        $query = $rawQuery;
        
        if (!empty($dialogHistory)) {
            $query = $dialogHistory . "User Query:\n" . $query;
        } elseif (!empty($context)) {
            $query = "Context:\n" . $context . "\n\nQuery:\n" . $query;
        }

        if ($photoId) {
            $imageBytes = $this->bot->downloadImage($photoId);
            if ($imageBytes) {
                $response = $this->bot->getModule('ai')->uploadImage($imageBytes, $query, $fixed);
            } else {
                $response = $this->bot->getModule('ai')->query($query, $fixed);
            }
        } else {
            $response = $this->bot->getModule('ai')->query($query, $fixed);
        }

        // If AI decided this message doesn't concern it, silently skip
        if ($isPassiveDialog && str_contains(trim($response), '[SKIP]')) {
            return;
        }
        
        $messageParams = [
            'nopreview' => 1,
            'reply' => true,
            'reply_to_message_id' => $replyTarget
        ];
        
        $sentMessage = $this->bot->sendMessage($response, $messageParams);
        
        $botMessageId = null;
        if (!empty($sentMessage['result']['message_id'])) {
            $botMessageId = $sentMessage['result']['message_id'];
        }
        
        if ($botMessageId) {
            $this->bot->db->insert('bot_ai_dialogs', [
                'bot_name' => $this->bot->botName,
                'chat_id' => $chatId,
                'message_id' => $botMessageId,
                'reply_to_message_id' => $myMessageId,
                'role' => 'assistant',
                'content' => $response
            ]);
        }
    }
}
