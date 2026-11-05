# Thematic bot instances

One codebase serves independently deployed Telegram bot instances. The first
profiles are `koba` (the legacy default), `ingress` (PMN-I2), and
`prolosos` (Roman Ryabtsev community). Profiles are not
model tiers and are not Telegram identities.

## Platform-owned credentials

One private platform `config.php` stores common provider/database credentials
once in `shared`, with bot identities and policies in `bots`. Per-bot config
files are credential-free bootstrap shims, not independent configurations.
See [platform configuration](platform-config.md). A bot cannot override shared
service credentials; Telegram bot tokens and webhook secrets stay bot-scoped.

## Compatibility

Unconfigured Koba keeps its existing modules, reactions, storage namespace,
settings, language and Sol/Luna assignments. Profile modules are explicitly
registered; uninstalled modules have no passive hooks, callbacks or direct module
entrypoint. Prompt resources live under `profiles/` rather than in handlers.

PMN-I2 uses the same AI/history/media and chat-settings implementation. Its
private conversation retains the Visur/ATEX-N4 device role and requires `/code`
activation. Existing activations remain valid. **Group and supergroup `/q`, `/c`,
mentions and replies do not require activation.** Ordinary unrelated group
messages do not automatically call AI. Group replies use a general Ingress
community assistant prompt, not compulsory device roleplay. The legacy `/bottle`
and `/бутылка` commands are included.

The Ingress package also installs the shared antispam module (`/spam`, `/unspam`,
rules and switches in `/chatsettings`). Antispam defaults on; fuzzy matching
remains a separate default-off option. Group moderation does not require device
activation. Administrator protection, the 24-hour acquaintance rule and the
shared successful-command/30-second-notice cleanup remain unchanged. Existing
explicit group settings still override profile defaults.

Device code verification uses SHA-256 hashes in private instance configuration,
never an activation-code list in the source tree. `/code` is private-only; logs
and stored incoming activation commands are redacted. New activation records
contain a hash marker, not the submitted plaintext code. Do not expose codes in
support messages or group chats.

## Instance configuration

Deploy each instance into its own directory/process with its own private
`config.php`, or set `BOT_CONFIG_FILE` to an absolute private configuration path
for a shared read-only release. PHP workers must not mix instance configurations
in one long-lived process. Keep identity, credentials and runtime paths immutable
for that worker. Provider-wide rate limiting remains shared where appropriate.

Bot identity/policy keys in the platform's `bots.<id>` record (not standalone
credential copies). Telegram transport belongs only to `shared.botApiHost`;
never set it in a bot record. New instances inherit the local large-file API.
See [platform configuration](platform-config.md#shared-telegram-transport).

```php
'instanceId' => 'pmni2',
'botProfile' => 'ingress',
'allowedProfiles' => ['ingress'],
'botUsername' => 'PMN_I2_BOT',        // Actual Telegram username, no @.
'storageBotName' => '@LegacyName',   // Preserve the existing DB namespace.
'webhookSecret' => '<private random webhook secret>',
'runtimeRoot' => '/absolute/private/pmni2-runtime',
'dbHost' => 'localhost',
'dbName' => 'ingress_missions',
'dbPrefix' => 'pmncore_',
'pmnAccessCodeHashes' => [/* SHA-256 => optional agent label; private config */],
```

`botName` remains supported. If `storageBotName` and `botUsername` are absent,
legacy naming is unchanged. Database name/host are configurable for the main
runtime. Existing maintenance utilities may retain legacy defaults; use separate
per-instance deployments for those utilities rather than sharing their working
directories. Cron identifiers are instance-specific and cannot replace the Koba
worker. Do not schedule the BABYMETAL collector for an Ingress-only instance.

An Ingress instance without an explicit `chatAiPolicy` defaults to Luna, image
analysis enabled, web search and image generation/editing disabled. Explicit
instance model policies remain separate from theme selection. `/chatsettings`
can turn chat AI off, but cannot promote a model tier or bypass private activation.

Use separate databases when practical, or dedicated table prefixes with
bot-scoped migration/copy verification on existing shared hosting. Never point a
new instance at all of Koba's state and rely only on changing the display name.
The migrated PMN namespace should contain only its existing rows, not Koba's
history, feed state, subscriptions, wallets or personal memory. Telegram file IDs
are bot-specific; do not share them between bots. Use separate runtime roots for
cache, media and logs. Paths must not be selected by a Telegram message.

## Future universal bot and per-group themes

An instance can explicitly install multiple profiles:

```php
'botProfile' => 'koba',
'allowedProfiles' => ['koba', 'ingress'],
```

The `theme` field in the existing revisioned chat configuration selects the
profile for one bot/group. Assignment changes use the same CAS revision and audit
trail as other settings. Theme changes cannot install unknown packages, alter
credentials, change AI tiers or transfer state from another Telegram bot.

The privileged operational entrypoint is:

```sh
php cli_chat_theme.php --chat-id=-123 --theme=ingress --actor-id=123 --revision=0
```

The actor must be a configured instance superadmin. Use the current revision;
stale writes fail. No production theme assignment is changed merely by deploying
this feature. A public/admin web UI or Telegram theme picker is **not included**
in this milestone; it should call this same validation/audit layer with live
current-group authorization and instance-installed profile restrictions. Do not
accept arbitrary prompt text or PHP module names from that interface.

History remains scoped to the same bot/group when a theme changes; changing theme
is not a request to erase or transfer that history. Existing forum-topic history
partitioning is not changed by this release. A later product decision can add
separate thematic conversations with an explicit migration.

## Two bots in one group

Use explicit `/q@BotUsername` targets when both bots handle the same commands.
Only the leading command suffix is parsed; arguments and mentions are preserved.
Commands targeting another bot are ignored before passive processing. Bot-authored
messages do not trigger responses. Bare commands can reach both bots if both have
access to the update: designate a command/moderation owner or use explicit targets.
Select one welcome/moderation owner; shared code does not coordinate bans between
independent instances automatically.

## Verification and rollout

Run the existing regression suite plus `scratch/test_bot_profiles.php`. The latter
covers profile allowlists, module inventory, prompt separation, exact command
routing, activation redaction/gates, PMN group behavior, real module registration,
settings visibility and revisioned/audited per-bot/per-group assignment. Set
`KOBA_MULTIBOT_MYSQL_TEST_CONFIG` to a private deployment config for isolated
MySQL temporary-table acceptance; no production settings are changed by that test.

Deploy dependencies and `profiles/` with the shared helpers before application
handlers. For PMN, stage code/config and an isolated copy of legacy data first.
Pause old webhook delivery without dropping queued updates, take the final data
copy, register the new secret-protected endpoint, then independently verify the
webhook, application hashes, preserved activation inventory and model policy.
Keep the old application and rollback configuration intact. Never print Bot API
URLs containing credentials, and do not send synthetic live messages for testing.


## ProLosos community instance

The `prolosos` profile is the bot for Roman Ryabtsev's community, not a persona
impersonating the artist. It installs ten reusable modules: AI, conversation,
chat settings, help, question, privileged settings, learned spam controls,
summary, translation and welcome configuration. It does not install Koba's
songs/economy/games or Ingress device activation. Private chats and groups need
no activation code. Ordinary group discussion does not automatically invoke AI;
commands, bot mentions/aliases and replies use the shared routing.

The initial instance explicitly uses Luna with visual analysis enabled, web
search and image generation/editing disabled. AI chat defaults on; automatic
moderation, profanity reactions, welcome and join cleanup default off until chat
administrators opt in. The optional default welcome is profile-selected and
localized; legacy Koba and PMN welcome behavior is unchanged. A future universal
instance can allowlist this profile for revisioned per-group assignment.

The token is obtained from the exact private vault item during provisioning,
verified against Telegram `getMe`, and retained only in private runtime config.
The installation starts with a fresh table namespace, never copied chat/user
state from another bot. The group itself is not joined or guessed during setup;
its owner adds the bot after webhook and independent worker verification.
Telegram group privacy may limit ordinary message delivery. Explicit targeted
commands and @mentions work with privacy enabled; moderation requires the
appropriate Telegram administrator rights in the actual group.

## Spam command reliability and cleanup

Membership reads retry once after a transport failure or transient Telegram
server error. Throttling, permission failures and invalid successful responses
remain fail-closed; an unavailable role never permits moderation. Diagnostic
records include only controlled outcome/attempt/error-code metadata, not tokens,
API URLs, response descriptions or user identities.

After a successful manual `/spam` action (including delete-only for established
or unknown-age users), its command is removed immediately and the confirmation
is removed after 30 seconds. All replies are sent before the source command is
removed. Error/incomplete-action notices remain visible, and duplicate updates
do not create additional confirmations or cleanup jobs. Rules remain available
in `/chatsettings` after their transient confirmation disappears.

Cleanup jobs persist in the instance's private runtime data directory. The
detached `cli_message_cleanup.php --wait` runner handles the 30-second deadline
without sleeping in the webhook request. It uses the same immutable private
config and cannot consume another instance's queue. The existing minute worker
also drains due jobs as recovery after interrupted runners; recovery can be
later than the normal deadline. Telegram throttling is respected and permanent
failures are bounded/retained for diagnosis. Deployment must include the cleanup
helper and CLI before publishing handlers that schedule it. No extra public
endpoint or new permanent cron entry is needed.

Every newly opened `/chatsettings` panel is scheduled for deletion 120 seconds
after creation, across all profiles, including superadmin private chats. The
user's command and access-denied/error notices are not deleted by this timer.
Callback edits reuse the same panel and do not reset its creation deadline.
The detached cleanup runner covers both the 30- and 120-second deadlines;
minute-worker recovery remains available after interruption.

## First-interaction notifications

The shared engine observes both first messages and first callback interactions.
A callback registers its actor, not the sender of the bot's panel, before role
lookup/permission initialization. A cached membership profile alone does not
prove prior interaction: the existing per-bot settings row distinguishes that
case. Previously interacting users retain their marker and are not re-notified
after deployment. A short per-user lock serializes marker creation; notification
transport runs outside that lock. Profile refresh, recipients, access policy and
private activation remain unchanged. This does not replay historical notices.
