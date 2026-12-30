<?php

declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

final class WelcomeMessage
{
    public static function render(array $settings,array $user,?LanguageCatalogue $languages=null): ?string
    {
        if(empty($user['id']) || !empty($user['is_bot']) || !$settings['features']['welcome_enabled']) { return null; }
        $mention=StringsHelper::formatTelegramMention((int)$user['id'],$user);
        $template=$settings['welcome_template'];
        if($template==='') { return Localization::text($settings['welcome_key']??'common.welcome',['name'=>$mention],$settings['locale'],$languages); }
        // Custom templates are plain text. Only the generated mention is trusted HTML.
        return str_replace('{name}',$mention,htmlspecialchars($template,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
    }
}
