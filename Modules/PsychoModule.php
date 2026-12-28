<?php

namespace kirde\KobametalBot\Modules;
require_once dirname(__DIR__).'/Helpers/AiResult.php';
use kirde\KobametalBot\Helpers\AiResult;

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
        return $this->bot->t('help.psycho');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->requireAiText()) { return; }
        if (empty($params)) {
             $params = explode(' ', BabymetalSongs::randomSongName());
        }

        $fixed = 'Ты психолог, который специализируется на BABYMETAL. 
        Тебе назовут примерно песню BABYMETAL или ту, где они принимали участие, и ты должен проанализировать её содержимое и составить психологический портрет того, кому она нравится.
        Отвечай обращаясь к человеку на ты, не упоминай, что ты ИИ. 
        Если песня не имеет отношения к BABYMETAL, то скажи о том, что не видишь связи этой песни с BABYMETAL и не анализируй. 
        Не предлагай дополнительных действий.
        Ты пишешь сообщения, которые будут отправляться в Telegram как Rich Message в формате Markdown. Используй стандартную разметку Markdown (жирный, курсив, заголовки #, списки, таблицы, цитаты, спойлеры ||spoiler||, ссылки [text](url), код).
        Вот список песен BABYMETAL (включая те, что вышли после тренировки модели): ' . implode(', ', BabymetalSongs::allSongNames());
        
        $response = AiResult::attempt(fn() => $this->bot->getModule('ai')->query(implode(' ', $params), $fixed));
        if ($response === null) {
            $this->bot->sendMessage($this->bot->t('common.model_failed'), ['reply' => true]);
            return;
        }
        $this->bot->sendMessage($response, ['reply' => true, 'parse_mode' => 'markdown']);
    }
}
