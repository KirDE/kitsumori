# Platform settings in the database

One private file named by `BOT_PLATFORM_CONFIG_FILE` bootstraps all bots. Version 3
contains only a database connection, table prefix and a separate random 256-bit
settings key. Protect it as a credential. The shared `bot_platform_config` table
contains a single revisioned snapshot encrypted with AES-256-GCM. Each revision
uses a fresh nonce and authenticates the table, row and version. This protects
provider credentials, bot tokens and routing secrets as well as operator text.
Keep the key backup separate from SQL backups. Losing both copies of the key
makes the snapshot unreadable. The runtime fails closed if loading fails.

## Initial setup and upgrade

Use the current engine and PHP with OpenSSL. For a fresh install, first prepare
the [version 2 import document](single-deployment-migration.md#single-external-configuration)
with an explicit database name, create the empty database and private directories
and install the engine files. For an existing installation leave its registry
in place. Keep the file and writable backup directory outside the web root,
accessible only to the service account. Run as that account, with the same
absolute configuration path and PHP binary as the scheduler. The service
account must own the file. A privileged login must switch to that account
before migration or rollback to keep the 0600 bootstrap readable by PHP.

```sh
php cli_platform_settings.php --dry-run
php cli_platform_settings.php --migrate
php cli_platform_settings.php --status
```

The preflight validates the topology, credentials' presence, bot identities,
references, profiles, jobs and JSON round trip and connects to the target database.
An old registry without a database name must resolve to one existing schema.
The selected name is pinned on import. The dry run makes no writes.
Migration saves the original and recovery bootstrap privately under `backupRoot`
as `platform-v2-<suffix>.php` and `platform-v3-<suffix>.php`. The suffix is the
first 20 hexadecimal digits of SHA-256 of the absolute registry path. Both files
use mode 0600. It creates the settings table, inserts only when empty, reads
the encrypted result back and atomically switches the original file to v3.
Do not rotate credentials or deploy concurrently with this operation.
On a fresh installation continue with `php cli_platform.php --schema`, reconciliation
and the [shared scheduler setup](single-deployment-migration.md).
Inspect `php cli_ci_health.php` on an active deployment. No per-bot provisioning
or extra workers are needed.

## Resolution and management

The webhook, log viewer, scheduler, CLI tools, deployment helper and workers use
the same loader. Each process resolves the following layers.

1. Shared options include service credentials, integrations, provider and AI
   defaults, limits, destinations, permissions, schedules and the common runtime.
   Deployment paths, checks and the invoker URL belong to the same snapshot.
2. Bot entries select a profile and supply names, aliases, appearance, identity,
   feature and operating defaults. Bot values replace shared values at the top
   level. Super administrator lists are additive. Scheduled jobs follow the
   scheduler's per-name overrides. Profiles hold reusable modules, prompts,
   personas and resources. Locale catalogues contain translated overrides.
   Changing a shared profile affects all its consumers. Use a separate profile
   name for changes intended for one bot.
3. For bots using runtime policies, the saved policy for chat zero overrides
   initial defaults, then the specific chat policy applies. Manage these through
   `cli_runtime_settings.php`. Existing bot/chat policy revisions survive import.
   Chat settings including activation and local feature choices continue to apply
   within the effective capabilities. Use `/chatsettings` to change them.
   A stored feature cannot grant a missing module or administrator permission.

Use the revision from `--status` and send a JSON list on standard input.
For example, with synthetic identifiers and revision 1:

```sh
php cli_platform_settings.php --patch --revision=1 <<'JSON'
[
  {"path":["bots","example","alias"],"value":"Example"},
  {"path":["bots","example","developerNoticeRecipient"],"remove":true}
]
JSON
```

Use a private stream for credentials. Keep secrets out of shell arguments, history,
logs and repository files. A path is a list of object keys or list indices.
Use `value` to assign a value or `remove` to delete an existing option.
A batch may create a profile and add a complete bot record with a new ID at
`["bots","new-id"]`. The scheduler discovers it. Stable storage identities,
connection settings and deployment paths are protected. A stale revision or
invalid batch fails without partial changes. A successful edit increments the
revision and is visible to subsequent requests and workers. A second migration
preserves the current revision. Operations report counts and revisions only.

The optional [music sync job](single-deployment-migration.md#automatic-additions)
uses the same revision check when adding tracks to a profile.

## Recovery

Run `php cli_platform_settings.php --rollback` to restore the original file
and leave the database revision intact. Use this before reverting to engine
code that predates v3. If the database or key is unavailable, copy the protected
v2 backup to a temporary file beside the bootstrap, set mode 0600 and atomically
rename it over the bootstrap. Keep the v3 recovery file. The file-based fallback
uses the original settings, including the old credentials. Check any intervening
rotations first. No chat data, policy, history or SQL dump needs restoration.
Run `--migrate` again to reactivate the preserved revision from the same
database. After changing bootstrap files ensure any PHP workers that disable
OPcache timestamp validation reload the file.
