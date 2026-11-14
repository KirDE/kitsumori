<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Modules;
use kirde\KobametalBot\IncomingMessage;
class BottleModule extends Module
{
    public function getName(): string { return 'bottle'; }
    public function getCommands(): array { return ['/бутылка','/bottle']; }
    public function getDescription(): string { return $this->bot->t('activation.bottle_help'); }
    public function handle(IncomingMessage $message,array $params): void
    {
        $name=$params?trim(implode('_',$params),'"'):($message->data['message']['from']['username']??'');
        $this->bot->sendMessage($this->bot->t('activation.bottle',['name'=>$name]),['nohtml'=>true]);
    }
}
