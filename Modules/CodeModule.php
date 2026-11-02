<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Modules;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\PmnAccess;

/** Device activation is private-chat only. Codes live in private runtime config. */
class CodeModule extends Module
{
    public function getName(): string { return 'code'; }
    public function getCommands(): array { return ['/code']; }
    public function getDescription(): string { return $this->bot->t('pmn.code_help'); }
    public function handle(IncomingMessage $message,array $params): void
    {
        if (!PmnAccess::isPrivate($message->data['message']??[])) {
            $this->bot->sendMessage($this->bot->t('pmn.private_only'),['reply'=>true]); return;
        }
        if (count($params)!==1 || strlen($params[0])>128) {
            $this->bot->sendMessage($this->bot->t('pmn.code_usage'),['reply'=>true]); return;
        }
        $label=PmnAccess::verify($params[0],$this->bot->privateActivationHashes());
        if ($label===null) { $this->bot->sendMessage($this->bot->t('pmn.invalid_code')); return; }
        // Do not store another plaintext copy of a device code.
        $this->bot->setSetting('access_code','sha256:'.hash('sha256',mb_strtolower(trim($params[0]))));
        $this->bot->sendMessage($this->bot->t('pmn.activated',['agent'=>$label]),['nohtml'=>true]);
        $this->bot->sendMessage(file_get_contents(dirname(__DIR__).'/profiles/ingress/onboarding.txt'),['nohtml'=>true]);
    }
}
