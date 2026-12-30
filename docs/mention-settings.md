# Addressing the bot in a chat

Open `/chatsettings` and select **How to address the bot**. The private panel
shows the active names or profile patterns and the bot's Telegram username.
The first switch controls all name and username triggers. The second controls
only the Telegram handle. To use just the handle, enable both switches and
select **Ignore names**.

Chat administrators and platform superadmins can also use these commands
in the destination chat.

| Command | Effect |
| --- | --- |
| `/chatsettings mentions` | Show the current settings. |
| `/chatsettings mentions off` | Disable mention triggers while keeping the saved choices. |
| `/chatsettings mentions on` | Enable mention triggers again. |
| `/chatsettings mentions username off` | Ignore the bot's Telegram handle. Use `on` to restore it. |
| `/chatsettings mentions names NAME, ALIAS` | Replace both profile name patterns with a comma-separated list. |
| `/chatsettings mentions names off` | Ignore natural names. |
| `/chatsettings mentions names reset` | Inherit the active profile's names again. |
| `/chatsettings mentions reset` | Remove every mention override for this chat. |

Names match literal words or phrases without regard to case. Supply up to
12 names of 48 characters each. Start each name with a letter or digit.
Spaces, periods, underscores, apostrophes and hyphens are also allowed.
Changes affect recognition only. The bot keeps its Telegram username.

Explicit `/q` and `/question` commands retain their usual behavior. Replies to
the bot can still enter the relevance check. Private chat defaults, activation,
AI chat permissions and model policy still apply. A matching alias and
@mention in one message produce a single question.

The `mentions` entry in `bot_chat_settings.config_json` belongs to one
`bot_name` and `chat_id`. Changes use the chat's revision and audit log.
Absent names inherit both `mention_pattern` and `alias_pattern` from the
current profile. An empty list disables natural names. Resets remove the
override, so later profile changes are picked up automatically.
