# Universal Telegram bot engine

## Per-chat settings

Use `/chatsettings` in the target chat. Current Telegram administrators/owners
and bot super administrators listed in `config.php` under `superAdminIds` may
manage that chat. Every button press rechecks authority and binds the panel to
its actual chat. Existing `/settings` remains a separate bot-wide permission tool.

```php
'superAdminIds' => [123456789], // Telegram user IDs, not usernames or chat IDs
```

Deployment never inserts administrators or edits instance credentials. Runtime
super-administrator authority comes only from the external configuration. The
localized settings panel controls independently installed capabilities; defaults
come from external profiles and per-bot/per-chat database policy, not fixed chat IDs.

Settings are ordinary validated JSON in `bot_chat_settings`, keyed by bot/chat.
Changes use a revision check and append `bot_chat_settings_audit` records. These
flags do not grant personal permissions, bypass quotas, or alter Telegram chat
permissions. A missing bot moderation right is shown separately from the requested
enabled state. Disabled downloaders are silent, including retry buttons and queued
work. Disabling admission protection cancels pending bans and clears old offence
counters under the same per-chat lock; re-enabling processes new admissions only.

The panel edits one message. Stale buttons refresh instead of overwriting newer
changes. Run `php scratch/test_chat_settings.php` for isolated regression checks.

The BABYMETAL feed collector is part of this repository. It gathers fresh
YouTube, Google News, Bing News, and web mentions and publishes them through
the Kobametal Telegram bot.

Run it from CLI (normally every ten minutes):

```bash
php cli_babymetal_feed.php
php cli_babymetal_feed.php --dry-run
php cli_babymetal_feed.php --prime # seed current results without publishing
```

Optional `config.php` keys are `babymetalFeedChatId` (defaults to
`@babymetalfeed`), `babymetalFeedState`, and `botApiHost` (defaults to the
existing local Telegram Bot API at `http://127.0.0.1:8081`). Deduplication is
stored in the prefixed MySQL table `bot_babymetal_feed_seen`. A legacy JSON
state file is imported automatically when present. `ViktorMusic` and
`Jesse Cochran AKA El Jesso` are explicitly blocked by the YouTube filter.

The collector supplements the web search with YouTube Data API `search.list`
every 30 minutes, requesting newly published short-duration videos so Shorts are not missed.
Store the API key in `.youtube-api-key` (mode `600`), or configure
`youtubeApiKey` / `youtubeApiKeyFile`. The current default `search.list` bucket
is 100 calls per Pacific day. This collector limits itself to 80, leaving a
20-call margin for deployments, manual checks, and other project users.
Historical backfill is disabled; legacy pending pages and cursors are discarded.
The web search remains enabled as a fallback and for longer videos; incremental
API searches overlap the previous successful poll by five minutes.

YouTube `Priority mention` is granted only by the uploader's immutable channel
ID in `PRIORITY_YOUTUBE_CHANNEL_IDS`, for both API and web-search results.
The verified channels are `@BABYMETAL`, `@metalverseworld`, `@ElectricCallboy`,
`@summersonic`, `@LoudwireMusic`, `@KERRANGofficial`, and `@rocksound`.
IDs were resolved through YouTube `channels.list` on 2026-10-13. In particular,
`@METALVERSEOFFICIAL` is not `@metalverseworld`. Display names, handles alone,
and missing IDs never grant priority. Relevant fan videos remain eligible as
ordinary feed items. The former `BABYKLOK` display-name alias has no verified
dedicated channel and therefore is not an identity allowlist entry.




## Repository and CI/CD

The active repository is [KirDE/kobametal-bot](https://github.com/KirDE/kobametal-bot).
See [GitHub migration and deployment](docs/github-deployment.md) for the CI,
production environment, secret handling, history rewrite and cutover contract.
