# Single deployment: architecture, migration and rollback

## Architecture

There is one installed application and Composer dependency tree at the canonical
`kobametal` directory. GitLab CI publishes application code **only there**.
`pmni2-core` and `prolosos` are compatibility routes, not application installs:
small entrypoint adapters select their credential-free config shim, then execute
the canonical script. Compatibility class/resource paths are symlinks to that
same physical code. Future deployments do not copy or synchronize bot code.

The existing private `kobametal-platform/config.php` remains the sole credential
registry. Its bot records own tokens, webhook secrets, table prefixes, runtime
roots and identity; shared service credentials remain platform-owned. Bot
selection is never derived from update JSON, query parameters, username claims,
or Telegram message content. Webhook routes select a fixed bot. The canonical
route keeps its existing Koba default and secret validation.

CLI jobs can select a registered identity explicitly:

```sh
BOT_ID=pmni2-core /opt/plesk/php/8.3/bin/php cli_bot_guard.php
BOT_ID=prolosos /opt/plesk/php/8.3/bin/php cli_migrate.php
```

Accepted IDs are `kobametal`, `pmni2-core`, and `prolosos`. Unknown IDs and
simultaneous BOT_ID/BOT_CONFIG_FILE selectors fail closed. For a new identity,
add its private registry record, credential-free config shim, allowed deployment
ID and CI identity loop together. The bot's public username is configuration,
not an authentication mechanism or an arbitrary filesystem path.

Old CLI paths remain functional through adapters. Cron installation references
the canonical worker and explicitly passes the selected config path; each bot
retains its own lock, logs and marker. Spawned deletion workers inherit the same
identity through BOT_CONFIG_FILE, with BOT_ID cleared to avoid ambiguity.
One PHP process owns one immutable configuration; never switch bots in-process.

Runtime data is not shared: existing prefixes, policy records, learned-spam rules,
message history, media paths, activation settings, models and private diagnostic
recipient remain unchanged. RuntimeRoot-based fallback paths now include feed
state/locks, backfill markers/logs and media organization. Koba's legacy local
paths remain valid. Historical data is not relocated or reprocessed by cutover.
Legacy flat-config mutation CLIs reject selected-bot execution; use the existing
DB-backed `cli_runtime_settings.php` instead.

## Deployment and cutover

1. Record source commit, successful source CI, deployment state, config/policy
   fingerprints, webhook URL/pending count, per-bot settings/rules and crontab.
   Preserve a private rollback archive outside the document root.
2. Merge only after required source checks pass. Wait for the exact production
   pipeline to succeed. CI installs dependencies once and applies migrations to
   all registered identities before publishing dependent code. It performs
   per-identity smoke checks and installs identity-pinned cron jobs.
3. On the installed canonical application, run `php cli_single_deployment.php`.
   Review the plan and ensure the reported private vhost directory is correct.
4. Run `php cli_single_deployment.php --apply`. This replaces secondary
   entrypoints/config shims atomically, archives legacy source into a private
   timestamped directory and replaces compatibility paths with canonical links.
   It preserves images, songs, logs, data, dumps, insta, private configs and keys.
   The command uses an exclusive lock and is restart-safe. Run only from the
   canonical installation, never from a secondary wrapper. No Telegram API calls,
   database writes, webhook registration or cron edits occur in this command.
5. Inspect the actual rollback directory printed by the command. Confirm both
   secondary routes have adapters and canonical symlink targets, not duplicate
   Helpers, Modules or vendor trees. Verify the canonical tracked-source hashes.
6. Run installed regression checks, policy/identity isolation checks and HTTP
   health checks for all bots. Inspect getWebhookInfo without registering again.
   Compare config, settings, rules, runtime roots, prefixes and unrelated cron
   entries against baseline. Never publish synthetic messages or replay historical
   moderation to test deployment.

Directory replacement is not a whole-platform atomic release. Entry adapters
are installed first while old code is still present. Directory-link replacement
has a short filesystem gap; perform cutover during low traffic, inspect error
logs, and retry incomplete links with the same command. Already-running PHP
requests may finish on old loaded classes. No old tree is deleted irreversibly.

## Subsequent releases

Use the normal single GitLab pipeline; there is no sibling-rsync acceptance step.
Migrations and operational checks are per bot, but code/dependencies deploy once.
Adding a new executable entrypoint requires re-running the topology command to
create its secondary adapters. Existing directory symlinks automatically see new
classes/resources. Do not run old release scripts that synchronize tracked files
into secondary endpoints: that would overwrite adapters or write through links.

## Rollback and partial failure

1. Stop conflicting deploy/cutover work and retain the exact failed-stage output.
2. If cutover was incomplete, prefer rerunning the same installed migration after
   fixing the specific error; matching adapters and links are skipped.
3. To restore three independent installations, restore the pre-release canonical
   version and replace secondary canonical links/adapters with their private
   archived originals. Check link status before restoring: never recursively copy
   into a symlink pointing at the canonical engine. Restore config adapters from
   the archive too. Preserve runtime/media directories and private credential
   registry without changes.
4. Restore only the three bot-guard cron entries from the pre-release snapshot;
   preserve unrelated jobs. Verify exact bot-specific locks and log destinations.
5. Recheck all webhook endpoints, installed source, effective policies and recent
   errors. No schema rollback is needed for this transition: it adds no migration.

A successful test or pipeline alone is not proof that cutover finished. Completion
requires physical topology, installed behavior and preservation checks above.
