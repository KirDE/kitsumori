<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class QuestionModule extends Module
{

    private function formatUserLabel(array $user): string
    {
        $firstName = trim((string)($user['first_name'] ?? $user['user_first_name'] ?? ''));
        $lastName = trim((string)($user['last_name'] ?? $user['user_last_name'] ?? ''));
        $username = trim((string)($user['username'] ?? $user['user_username'] ?? ''));
        $userId = $user['id'] ?? $user['user_id'] ?? null;

        $displayName = trim($firstName . ' ' . $lastName);
        if ($displayName === '') {
            $displayName = $username !== '' ? '@' . ltrim($username, '@') : 'Telegram user';
        }

        $parts = [$displayName];
        if ($username !== '' && $displayName !== '@' . ltrim($username, '@')) {
            $parts[] = '@' . ltrim($username, '@');
        }
        if ($userId !== null && $userId !== '') {
            $parts[] = 'Telegram ID ' . $userId;
        }

        return preg_replace('/[\r\n\x00-\x1F\x7F]+/u', ' ', implode(', ', $parts));
    }

    private function getDialogUserLabel($chatId, $messageId): string
    {
        $userId = $this->bot->db->get('bot_messages', 'user_id', [
            'AND' => [
                'bot_name' => $this->bot->botName,
                'chat_id' => $chatId,
                'message_id' => $messageId
            ]
        ]);

        if (!$userId) {
            return 'Unknown Telegram user';
        }

        $user = $this->bot->db->get('bot_users', [
            'user_id',
            'user_first_name',
            'user_last_name',
            'user_username'
        ], [
            'AND' => [
                'bot_name' => $this->bot->botName,
                'user_id' => $userId
            ]
        ]);

        return is_array($user)
            ? $this->formatUserLabel($user)
            : 'Telegram user, Telegram ID ' . $userId;
    }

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
        $chatId = $message->data['message']['chat']['id'] ?? null;
        $userId = $message->data['message']['from']['id'] ?? null;
        $currentUserLabel = $this->formatUserLabel($message->data['message']['from'] ?? []);

        $chatSettings = $this->bot->getSettings($chatId);
        $hasPermission = isset($chatSettings['q']) && $chatSettings['q'] == 1;
        $isAdmin = in_array($userId, $this->bot->adminIds) || $this->bot->checkPermissions('admin', $userId);

        if (!$hasPermission && !$isAdmin) {
            return;
        }

        $reply = $message->data['message']['reply_to_message'] ?? null;
        $replyToMessageId = $reply['message_id'] ?? null;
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
                    $prefix = $dlg['role'] == 'user'
                        ? 'User [' . $this->getDialogUserLabel($chatId, $dlg['message_id']) . ']'
                        : 'You';
                    $dialogHistory .= $prefix . ": " . $dlg['content'] . "\n\n";
                }
            }
        }

        $rawQuery = implode(' ', $params);

        // User query insert is deferred until after SKIP check for passive dialogs

        $fixed = 'Ты одна из участниц группы BABYMETAL (SU-metal, Moa-metal, MOMO-metal, Yui-metal) или их продюсер Коба-метал. 
        Не упоминай об этом и не предлагай помочь как ИИ. Не здоровайся. 
        Отвечай на том же языке, как к тебе обращаются. 
        Старайся отвечать только на поставленный вопрос правдоподобно и реалистично, не упоминая, что ты ИИ. 
        Старайся не предлагать follow-up-actions, кроме случаев, если это необходимо для ответа. 
        Если вопрос слишком технический или вне сферы возможных знаний BABYMETAL, то отшутись. 
        Если тебя просят что-то написать, то не пиши, если это не соответствует ценностям и знаниям той персоны, от кого отвечаешь. 
        Старайся не употреблять ненормативную лексику.
        Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, списки, таблицы, цитаты, спойлеры ||spoiler||, ссылки [text](url), код).
        Подписывай сообщение именем того, кто отвечал.';

        $fixed .= "\nЭто групповой Telegram-чат. Метка каждого сообщения пользователя содержит его имя, username и стабильный Telegram ID. Пользователи с разными Telegram ID — разные люди. Не приписывай одному человеку слова другого и учитывай, кто именно задал текущий вопрос.";

        if ($isPassiveDialog) {
            $fixed .= "\nЭто продолжение диалога в групповом чате. По умолчанию ты НЕ отвечаешь.
            Ответь ровно одним словом [SKIP], КРОМЕ случаев когда:
            - пользователь задаёт тебе прямой вопрос (есть вопросительный знак или вопросительная конструкция, адресованная тебе)
            - пользователь явно обращается к тебе по имени или просит тебя что-то сделать
            - пользователь явно продолжает диалог с тобой, отвечая на твой предыдущий ответ по существу
            Во всех остальных случаях — включая комментарии, реакции, обсуждение твоего ответа между пользователями, эмоции, короткие реплики — отвечай [SKIP].
            Если сомневаешься — [SKIP].";
        }
        
        $query = $rawQuery;
        
        if (!empty($dialogHistory)) {
            $query = $dialogHistory . "Current user [" . $currentUserLabel . "]:\n" . $query;
        } elseif (!empty($context)) {
            $query = "Context:\n" . $context . "\n\nCurrent user [" . $currentUserLabel . "]:\n" . $query;
        } else {
            $query = "Current user [" . $currentUserLabel . "]:\n" . $query;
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

        // Insert user query only after confirming we will actually respond
        $this->bot->db->insert('bot_ai_dialogs', [
            'bot_name' => $this->bot->botName,
            'chat_id' => $chatId,
            'message_id' => $myMessageId,
            'reply_to_message_id' => $replyToMessageId,
            'role' => 'user',
            'content' => $rawQuery
        ]);
        
        $messageParams = [
            'nopreview' => 1,
            'reply' => true,
            'reply_to_message_id' => $replyTarget,
            'parse_mode' => 'markdown'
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