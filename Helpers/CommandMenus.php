<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Operate only on complete scope/language pairs owned by the operator. */
final class CommandMenus
{
    private static function target(array $item): array
    {
        $scope = $item['scope'] ?? [];
        $type = $scope['type'] ?? '';
        $language = $item['language_code'] ?? '';
        $fields = match ($type) {
            'default', 'all_private_chats', 'all_group_chats', 'all_chat_administrators' => ['type'],
            'chat', 'chat_administrators' => ['type', 'chat_id'],
            'chat_member' => ['type', 'chat_id', 'user_id'],
            default => throw new \InvalidArgumentException('Unknown command scope'),
        };
        if (array_diff(array_keys($item), ['scope','language_code','delete']) || !is_bool($item['delete'] ?? false)
            || !is_string($language) || !preg_match('/^(?:[a-z]{2})?$/D', $language)
            || count($scope) !== count($fields) || array_diff($fields, array_keys($scope))
            || (in_array('chat_id', $fields, true) && (!is_int($scope['chat_id']) || !$scope['chat_id']
                || ($type !== 'chat' && $scope['chat_id'] > 0)))
            || ($type === 'chat_member' && (!is_int($scope['user_id']) || $scope['user_id'] < 1))) {
            throw new \InvalidArgumentException('Invalid command scope');
        }
        ksort($scope);
        return ['scope' => $scope, 'language_code' => $language];
    }

    private static function normalize(array $commands): array
    {
        $normalized = [];
        foreach ($commands as $item) {
            if (!is_string($item['command'] ?? null) || !is_string($item['description'] ?? null)) {
                throw new \RuntimeException('Invalid command response');
            }
            $normalized[] = [$item['command'], $item['description'], $item['is_ephemeral'] ?? false];
        }
        return $normalized;
    }

    /** Preview all reads and validate the entire plan before performing the first write. */
    public static function sync(array $managed, callable $api, callable $render, bool $apply): array
    {
        $changes = [];
        foreach ($managed as $item) {
            $target = self::target($item);
            $key = json_encode($target, JSON_THROW_ON_ERROR);
            if (isset($changes[$key])) throw new \InvalidArgumentException('Duplicate managed command scope');
            $commands = !empty($item['delete']) ? [] : $render($target['scope'], $target['language_code']);
            $response = $api('getMyCommands', $target);
            if (($response['ok'] ?? false) !== true || !is_array($response['result'] ?? null)
                || !array_is_list($response['result'])) throw new \RuntimeException('Command inspection failed');
            $current = $response['result'];
            $method = self::normalize($current) === self::normalize($commands)
                ? null : ($commands ? 'setMyCommands' : 'deleteMyCommands');
            $changes[$key] = compact('method','target','commands','current');
        }
        if ($apply) {
            foreach ($changes as $change) {
                if ($change['method'] === null) continue;
                $args = $change['target'];
                if ($change['commands']) $args['commands'] = $change['commands'];
                $response = $api($change['method'], $args);
                if (($response['ok'] ?? false) !== true || ($response['result'] ?? null) !== true) {
                    throw new \RuntimeException('Command synchronization failed');
                }
            }
        }
        return array_values($changes);
    }
}
