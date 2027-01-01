<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use kirde\KobametalBot\Bot;

/** Presentation only. Each handler must still enforce its own permissions. */
final class CommandCatalogue
{
    /** Keep aliases grouped for /help and supply the same descriptions to Telegram. */
    public static function entries(Bot $bot): iterable
    {
        $actor = (int)$bot->userId;
        $super = in_array($actor, $bot->adminIds, true);
        $manager = null;
        foreach ($bot->getModules() as $module) {
            $commands = [];
            if (!$module->getCommands() || !$module->isEnabledForUser($actor)) continue;
            foreach ($module->getCommands() as $command) {
                $visible = match ($command) {
                    '/wrapped_me' => $bot->chatId <= 0,
                    '/wrapped_owner' => false,
                    '/joinrequests' => $actor > 0 && \kirde\KobametalBot\Modules\JoinRequestsModule::canReview($bot, (int)$bot->chatId, $actor),
                    '/user', '/u', '/rebuild_wallets' => $super,
                    '/settings' => $super || $bot->checkPermissions('admin'),
                    '/chatsettings', '/setwelcome', '/spam', '/unspam' =>
                        $manager ??= $bot->canManageChatSettings((int)$bot->chatId, $actor),
                    default => true,
                };
                if ($visible) $commands[] = $command;
            }
            if ($commands) yield [$commands, $module->getDescription()];
        }
    }

    public static function menu(iterable $entries, bool $group): array
    {
        $menu = [];
        foreach ($entries as [$commands, $html]) {
            $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $description = mb_substr(trim(preg_replace('/[\p{C}\s]+/u', ' ', $text)), 0, 256);
            foreach ($commands as $name) {
                // Local aliases can use Unicode. Telegram only accepts ASCII menu commands.
                if (!preg_match('~^/([a-z0-9_]{1,32})$~D', $name, $match)) continue;
                if ($description === '') throw new \RuntimeException('Empty command description');
                if (!$group && $name === '/wrapped_me') { continue; }
                $item = ['command' => $match[1], 'description' => $description];
                if ($group && in_array($name, ['/joinrequests', '/chatsettings', '/settings', '/spam', '/unspam'], true)) {
                    $item['is_ephemeral'] = true;
                }
                $menu[] = $item;
            }
        }
        if (count($menu) > 100) throw new \RuntimeException('Telegram command limit exceeded');
        return $menu;
    }
}
