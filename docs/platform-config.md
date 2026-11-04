# One platform, multiple bots

All service/database credentials have **one source of truth**: one PHP file
outside the public web root, with mode `0600` in a `0700` private directory.
The tracked implementation contains no credentials and deploy never replaces
this private file. Bot deployments are entrypoints of the same platform, not
independent service credential stores.

```php
<?php
return [
    'version' => 1,
    'shared' => [
        // Database and provider credentials, configured privately once:
        // dbUser/dbPass/dbPort, chatGptApiKey, geminiApiKey, perplexApiKey,
        // qwenApiKey, instaDownloaderRapidApiKeys, rapidApiSpotifyKey,
        // logViewerPassword.
    ],
    'bots' => [
        'bot-id' => [
            // This bot's identity: botName/botUsername, botApiToken,
            // webhookSecret, storageBotName, dbPrefix, runtimeRoot.
            // Its settings: theme, admin identities, activation policy,
            // default model/permissions and database operational-policy mode.
        ],
    ],
];
```

Per-bot `config.php` files are compatibility bootstrap shims only. They require
`Helpers/PlatformConfig.php` and load the same absolute private platform file
with a fixed, deployment-selected bot ID. They contain no arrays of credential
values and never accept the bot ID or config path from a Telegram message.
This also supports legacy clients that still directly include `config.php`.
Guard the bootstrap require with `class_exists(PlatformConfig::class, false)`:
maintenance/verification tools may read several bot shims in one PHP process,
and unconditional includes of different deployed copies would redeclare the
same class. This does not allow message-selected tenant switching.

`PlatformConfig` rejects per-bot overrides of platform service credentials and
rejects putting Telegram identity/private data namespaces into `shared`.
Only Telegram bot tokens and webhook secrets differ because they identify and
authenticate different bots. PMN activation hashes remain PMN-scoped access
policy. Provider availability must not require copying a key to a new bot.

The active `shared.instaDownloaderRapidApiKeys` array contains only keys which
passed a real v3 media extraction check. Rotation is retained within that verified
pool; failed/unsubscribed/old-version candidates stay out of runtime. Preserve an
unfiltered candidate list only in a private backup, not a second active source.
Revalidate new candidates before adding them to the shared active pool.

The effective provider keys come from `shared`; refreshing this single file
changes all fresh requests. The per-request immutable `RuntimeConfig` snapshot
and database-owned feature/model overrides remain unchanged. Shared credentials
do not turn on unavailable features, change model tiers, mix message histories,
remove PMN activation, or share private media/cache directories across bots.

Admin lists are explicit (missing means empty), never copied from another bot
or invented by a release-time legacy migration. Code deployment no longer runs
`cli_chat_settings_config.php`; the old CLI remains a separately invoked legacy
migration tool, not an automatic authority source.

## Recoverable cutover

1. Capture the effective per-bot configuration and private backups. Select the
   primary platform's common service credentials; preserve each bot's Telegram
   token, webhook secret, policies, data namespace, endpoint and private paths.
2. Stage the one private platform file; validate all bot records against their
   old non-service configuration (treat absent admin lists as empty).
3. Deploy the shared loader before changing bootstrap shims.
4. Atomically publish the private file and each tiny shim. Verify all three
   shims reference exactly the same canonical file and contain no credentials.
5. Compare all non-service settings, Telegram tokens/webhooks, DB namespaces,
   runtime paths, database policy and crontab. Verify shared field equality and
   private permissions, then make real API/download checks without publishing
   synthetic Telegram messages.
6. Keep pre-cutover backups private for rollback. Do not treat these archives
   as active configuration sources.
