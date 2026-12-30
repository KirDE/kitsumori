# Telegram command menus

Menu sync is opt-in. Define `commandMenus` on a bot in the
[platform settings](platform-config.md). Each record owns exactly one Telegram
scope and language. This synthetic example manages an English group menu,
a Spanish administrator menu and one member's default language menu.

```json
[
  {"scope":{"type":"all_group_chats"},"language_code":"en"},
  {"scope":{"type":"chat_administrators","chat_id":-20},"language_code":"es"},
  {"scope":{"type":"chat_member","chat_id":-20,"user_id":42}}
]
```

With the registry path and `BOT_ID` selected, run
`php cli_command_menus.php --preview`. Inspect the previous commands and new
descriptions by list index. Use `php cli_command_menus.php --apply` to reconcile.
An empty configuration performs no Telegram requests. Only changed menus
are written. An unknown response stops the operation. Repeat the preview
to check actual state before retrying.

The [Telegram scope order](https://core.telegram.org/bots/api#determining-list-of-commands)
uses the first matching menu. For groups, individual member menus take
precedence over chat administrator and chat menus, then wider scopes.
Language-specific commands precede the fallback at each scope. Each managed
list is complete and includes public commands appropriate to that scope.
Use a chat-specific scope for overrides to the bot defaults. Configure
individual membership for restricted commands that require personal rights.
The menu does not grant access. Handlers recheck permissions when invoked.

`/help` and menus use the same module commands and descriptions. The Telegram
menu uses plain descriptions up to 256 characters, marks private group
controls as ephemeral and omits aliases outside the Bot API command alphabet.
A menu over 100 commands is rejected. To retire a managed pair explicitly,
set `"delete":true` on the record and apply before removing it. Omitting a pair
leaves it alone, including any manually configured personal menu.
