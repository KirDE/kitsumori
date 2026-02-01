<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\BabymetalSongs;

class PsychoModule extends Module
{

    public function getName(): string
    {
        return 'psycho';
    }

    public function getCommands(): array
    {
        return ['/psycho', '/p'];
    }

    public function getDescription(): string
    {
        return 'Психологический анализ по песне BABYMETAL.';
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (empty($params)) {
             $params = explode(' ', BabymetalSongs::randomSongName());
        }

        $fixed = 'Ты психолог, который специализируется на BABYMETAL. 
        Тебе назовут примерно песню BABYMETAL или ту, где они принимали участие, и ты должен проанализировать её содержимое и составить психологический портрет того, кому она нравится.
        Отвечай обращаясь к человеку на ты, не упоминай, что ты ИИ. 
        Если песня не имеет отношения к BABYMETAL, то скажи о том, что не видишь связи этой песни с BABYMETAL и не анализируй. 
        Не предлагай дополнительных действий.
        Ты пишешь сообщения, которые будут отправляться в Telegram с parse_mode HTML. Используй только поддерживаемые теги: <b>, <i>, <u>, <s>, <span class="tg-spoiler">...</span>, <a href="...">...</a>, <code>, <pre>. Никаких других тегов или markdown. Экранируй HTML-сущности.
        Вот список песен BABYMETAL (включая те, что вышли после тренировки модели): ' . implode(', ', BabymetalSongs::allSongNames());
        
        $response = $this->bot->getModule('ai')->query(implode(' ', $params), $fixed);
        $this->bot->sendMessage($response, ['reply' => true]);
    }
}
