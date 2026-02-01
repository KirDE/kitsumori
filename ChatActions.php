<?php

namespace kirde\KobametalBot;

class ChatActions
{
    private Bot $bot;
    public function __construct(Bot $bot)
    {
        $this->bot = $bot;
    }

    public function chatCheck($message)
    {
        if ($this->bot->chatRestriction(false)) {
            return;
        }
        $pattern = '#(?<![а-яё])(?:(?:(?:у|[нз]а|na|(?:хитро|не)?вз?[ыьъ]|с[ьъ]|(?:и|ра)[зс]ъ?|(?:о[тб]|п[оа]д)[ьъ]?|(?:\S(?=[а-яё]))+?[оаеи-])-?)?(?:[её](?:б(?!о[рй]|рач)|п[уа](?:ц|тс))|и[пб][ае][тцд][ьъ]).*?|(?:(?:н[иеа]|(?:ра|и)[зс]|[зд]?[ао](?:т|дн[оа])?|с(?:м[еи])?|а[пб]ч|в[ъы]?|пр[еи])-?)?ху(?:[яйиеёю]|л+и(?!ган)).*?|бл(?:[эя]|еа?)(?:[дт][ьъ]?)?|сука|(?:(?:у|[нз]а|(?:хитро|не)?вз?[ыьъ]|с[ьъ]|(?:и|ра)[зс]ъ?|(?:о[тб]|п[оа]д)[ьъ]?|пр[еи])-?)?г[ао]ндон[а-яё]*|\S*?(?:п(?:[иеё]зд|ид[аое]?р|ед(?:р(?!о)|[аое]р|ик)|охую)|бля(?:[дбц]|тс)|[ое]ху[яйиеё]|хуйн).*?|(?:о[тб]?|про|на|na|вы)?м(?:анд(?:[ауеыи](?:л(?:и[сзщ])?[ауеиы])?|ой|[ао]в.*?|юк(?:ов|[ауи])?|е[нт]ь|ища)|уд(?:[яаиое].+?|е?н(?:[ьюия]|ей))|[ао]л[ао]ф[ьъ](?:[яиюе]|[еёо]й))|елд[ауые].*?|ля[тд]ь|(?:[нз]а|na|по|po)[хh])(?![а-яё])#ui';
        if (preg_match($pattern, $message)) {
            $phrases = [
                "Обнаружено грубое выражение!",
                "В тексте найдена нецензурная лексика!",
                "Засекли мат!",
                "Выявлено нецензурное слово!",
                "Найдено грубое слово!",
                "Матное выражение обнаружено!",
                "Нецензурная лексика зафиксирована!",
                "Грубое слово выявлено!",
                "Найдено запрещённое выражение!",
                "В тексте обнаружен мат!"
            ];
            $phrases2 = [
                "Пока я не сказал админам, исправь вот так:",
                "Исправь это, пока я не сообщил админам:",
                "Быстрее исправляй, пока админы не узнали:",
                "До того, как админы узнают, исправь это:",
                "Есть шанс исправить до того, как админы узнают:",
                "Исправь немедленно, пока админы не в курсе:",
                "Тебе лучше исправить это, пока я не сказал админам:",
                "Давай, пока админы не в курсе, исправляй это:",
                "Пока админы не узнали, сделай так, как нужно:",
                "У тебя есть время исправить до того, как я скажу админам:"
            ];
            $fixed = "Если сообщение явно оскорбительного характера, то перепиши его без мата. 
            Если невозможно переписать, то напиши короткое милое предложение от первого лица, описывающее тебя.
            В сообщении может быть транслит, не являющийся оскорбительным, но пишущийся похоже.
            Если сообщение нормальное - напиши 'false'";
            $reply = $this->bot->aiQuery($message, $fixed);
            if ($reply !== 'false') {
                $deductionMessage = "";
                $costMilli = 2000; // 2.0 FoxCoins
                
                // Try to deduct tokens
                $walletModule = null;
                foreach ($this->bot->getModules() as $mod) {
                    if ($mod->getName() === 'wallet') {
                        $walletModule = $mod;
                        break;
                    }
                }

                if ($walletModule) {
                    $orderId = (int)$this->bot->incomingMessage->data['message']['message_id'];
                    $spend = $walletModule->spendForImage( // Using spendForImage as it's the generic spend method we have
                        $this->bot->botName,
                        $this->bot->chatId,
                        $this->bot->userId,
                        $orderId,
                        $costMilli,
                        ['reason' => 'CHAT_CHECK_VIOLATION', 'original_message' => $message]
                    );
                    
                    if ($spend['spent']) {
                        $deductionMessage = "\n\n💸 Списано: <b>" . ($costMilli / 1000) . "</b> FoxCoins за допущенную грубость.";
                    }
                }

                $this->bot->sendMessage(
                    htmlspecialchars($phrases[array_rand($phrases)]) . "\n" . 
                    htmlspecialchars($phrases2[array_rand($phrases)]) . "\n" .
                    "<span class=\"tg-spoiler\">" . htmlspecialchars($reply) . "</span>" . 
                    $deductionMessage, 
                    ['reply' => true, 'parse_mode' => 'html']
                );
            }
        }
    }

    public function emojiCheck($textMessage)
    {
        if (stripos($textMessage, "🧠🧠🧠") !== false
            && in_array(5431817050165102289, $this->bot->incomingMessage->customEmojis)
            && in_array(5429364799932743953, $this->bot->incomingMessage->customEmojis)
            && in_array(5429159122538874556, $this->bot->incomingMessage->customEmojis)) {

            $this->bot->function = 'question';
            $this->bot->runModule('question', explode(' ', 'Тебя назвали гением, поблагодари за личную похвалу, как это сделал бы Коба'));
        } else if (stripos($textMessage, "🧠🧠") !== false
            && in_array(5431817050165102289, $this->bot->incomingMessage->customEmojis)
            && in_array(5429159122538874556, $this->bot->incomingMessage->customEmojis)) {
            $this->bot->function = 'question';
            $this->bot->runModule('question', 
                explode(' ', 'Креативно обидься на личное оскорбление, тебя назвали геем или даже как то похлеще (если сообщение в конце пустое), как это сделал бы Коба. 
                Не упоминай само оскорбление. вот сообщение (если оно есть можно упоминать): '.str_ireplace("🧠🧠", '', $textMessage.''))
            );
        }
    }

    public function keywordCheck($textMessage)
    {
        switch (mb_strtolower($textMessage)) {
            case 'меркари':
            case 'mercari':
                $reply = 'https://telegra.ph/kak-pokupat-na-mercari-02-16';
                break;
            case 'pmc':
                $reply = 'https://t.me/babymetal/4115';
                break;
        }
        !empty($reply) ? $this->bot->sendMessage($reply, ['reply' => true]) : false;
    }

    public function stringCheck($string)
    {
        if (time() < strtotime('2026-01-01 12:00:00') && (stripos(mb_strtolower($string), 'новы') !== false || stripos(mb_strtolower($string), 'ново') !== false)) {
            $this->bot->function = 'question';
            $this->bot->runModule('question', 
                explode(' ', 'Поздравь написавшего ('.$this->bot->userName.') с новым 2026 годом! . Если в сообщении что то особенное, то можно поздравить основываясь на это. вот сообщение: '.$string)
            );
        }
    }

    public function comboCheck()
    {
        // Get up to 300 recent messages (the latest [0] was just sent)
        $messages = $this->bot->db->select("bot_messages", [
            "message_id",
            "user_id",
            "message"
        ], [
            "AND" => [
                "bot_name" => $this->bot->botName,
                "chat_id" => $this->bot->chatId
            ],
            "ORDER" => ["message_id" => "DESC"],
            "LIMIT" => 300
        ]);

        if (count($messages) < 2) {
            // Not enough data for analysis
            return;
        }

        // Take the previous text from the chain (to understand if there was a chain)
        $comboText = $messages[1]['message'];
        $comboCount = 1; // Number of user participants in the chain
        $comboUsers = [$messages[1]['user_id']];
        $lastUser = $messages[1]['user_id'];

        // Iterate through history, starting from the second previous (to look back in the chain)
        for ($i = 2; $i < count($messages); $i++) {
            $msg = $messages[$i];
            // If the message text matches
            if ($msg['message'] === $comboText) {
                if ($msg['user_id'] !== $lastUser) {
                    // New user, increment counter
                    $comboCount++;
                    $comboUsers[] = $msg['user_id'];
                    $lastUser = $msg['user_id'];
                }
                // If the user is the same, skip (don't increment comboCount, keep lastUser)
            } else {
                // As soon as the text differs, the chain ends
                break;
            }
        }

        // Check: did the currently sent message break the chain?
        if (
            $messages[0]['message'] !== $comboText
            && $comboCount > 2 // chain of at least three different people
        ) {
            $usersCount = count(array_unique($comboUsers));
            $this->bot->sendMessage(
                "😈 Кккомбо из {$comboCount} сообщений от {$usersCount} участников прервано!",
                ['reply' => true]
            );
        }
    }
}