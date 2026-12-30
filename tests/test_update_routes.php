<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{SharedPlatform, TelegramUpdate, WebhookSubscription};
use kirde\KobametalBot\IncomingMessage;

require dirname(__DIR__).'/vendor/autoload.php';

function routeCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$parse = static fn(array $update) => new IncomingMessage('fixture',
    json_encode(['update_id' => 41] + $update, JSON_THROW_ON_ERROR));
$chat = ['id' => -103, 'type' => 'supergroup'];
$event = $parse(['chat_member' => ['chat' => $chat, 'from' => ['id' => 77], 'new_chat_member' => ['user' => ['id' => 99]]]]);
routeCheck($event->envelope()->supported() && $event->envelope()->type === 'chat_member'
    && $event->envelope()->senderId === 77 && $event->envelope()->chatId === -103
    && !isset($event->data['message']), 'membership actor and subject must remain distinct');
$event = $parse(['message_reaction' => ['chat' => $chat, 'message_id' => 84, 'actor_chat' => ['id' => -33]]]);
routeCheck($event->envelope()->senderId === null && $event->envelope()->updateId === 41
    && $event->envelope()->payload['actor_chat']['id'] === -33, 'no invented user for actor chat');
$event = $parse(['callback_query' => ['from' => ['id' => 29], 'message' => ['chat' => $chat, 'from' => ['id' => 42]]]]);
routeCheck($event->envelope()->senderId === 29 && $event->envelope()->chatId === -103
    && !isset($event->data['message']), 'callback uses button actor');
$event = $parse(['edited_message' => ['chat' => $chat, 'message_id' => 42, 'text' => 'new']]);
routeCheck($event->envelope()->type === 'edited_message' && $event->type === 'edited_message'
    && $event->data['message']['text'] === 'new', 'edited message retains its typed envelope');
$event = $parse(['future_update' => ['message' => ['text' => 'private sample']]]);
routeCheck(!$event->envelope()->supported() && $event->envelope()->type === 'future_update'
    && $event->type === null && !isset($event->data['message']), 'unknown event is not a message');
routeCheck(!$parse(['message' => [], 'callback_query' => []])->envelope()->supported(), 'ambiguous event rejected');

$profiles = [
    'minimal' => ['modules' => ['help'], 'features' => [], 'activation_required' => false],
    'social' => ['modules' => ['help', 'join_requests'], 'features' => [], 'activation_required' => false],
];
$minimal = ['profiles' => $profiles, 'botProfile' => 'minimal'];
$social = ['profiles' => $profiles, 'botProfile' => 'social'];
$core = TelegramUpdate::CORE;
sort($core);
routeCheck(in_array('message_reaction', $core, true), 'statistics do not depend on wallet');
$join = array_merge($core, ['chat_join_request']);
sort($join);
routeCheck(WebhookSubscription::plan($minimal)['updates'] === $core, 'no unhandled subscription by default');
routeCheck(WebhookSubscription::plan($social)['updates'] === $join, 'module contributes event');
routeCheck(WebhookSubscription::plan($minimal + ['allowedProfiles' => ['minimal','social']])['updates'] === $join,
    'an eligible chat theme contributes its handler');
$policy = SharedPlatform::initialPolicy($minimal);
$overridden = $minimal + ['runtimePolicies' => [0 => $policy, -103 => ['modules' => ['join_requests']]]];
routeCheck(WebhookSubscription::plan($overridden)['updates'] === $join, 'chat policy adds a handler');
routeCheck(WebhookSubscription::plan($social + ['runtimePolicies' => [0 => $policy]])['updates'] === $core,
    'effective database policy supersedes profile');
$explicit = WebhookSubscription::plan($overridden + ['allowedUpdates' => $core]);
routeCheck($explicit === ['updates' => $core, 'missing' => ['chat_join_request']], 'operator exclusion reported');
$default = WebhookSubscription::plan($overridden + ['allowedUpdates' => []]);
routeCheck($default['updates'] === [] && $default['missing'] === ['chat_member','message_reaction'],
    'empty list represents the Telegram default');
echo "telegram_update_routes=passed\n";
