# Registry-driven universal bot engine

## Contract

The repository contains engine code, optional feature modules, generic interface
text, and synthetic tests. It is **not an inventory of deployed bots**. Never add
instance IDs, usernames, endpoint directories, administrator/chat IDs, personas,
prompts or deployment-specific appearance to engine source or CI.

All installed instances are declared in a private PHP registry outside the
repository/document root. It owns shared credentials, individual tokens/secrets,
database namespaces, runtime roots, profiles, public identity and deployment
routes. The existing PHP package namespace is a compatibility API name, not an
instance selector or a registered bot identity.

Adding twenty bots means adding twenty registry records and routes (plus their
external profile packages when needed), then invoking the same generic route
provisioner. It requires **zero PHP or CI changes and no new engine deployment**.
There is no enum, switch, directory-name inference or default production bot list.

## External registry schema

The location is supplied through `BOT_PLATFORM_CONFIG_FILE` in the operator's
environment / CI configuration store. Never commit the actual file. Schematic
example (all values below are placeholders):

```php
return [
    'version' => 1,
    'shared' => [
        // Shared database/provider credentials, loaded privately.
        'profileRoot' => '/private/operator/profiles',
        'translationRoot' => '/private/operator/translations',
    ],
    'bots' => [
        'tenant-alpha' => [
            'botName' => 'ExampleAssistant',
            'botApiToken' => '<private>',
            'webhookSecret' => '<private>',
            'botHost' => 'https://example.invalid/bots/alpha/',
            'dbPrefix' => 'tenant_alpha_',
            'runtimeRoot' => '/private/operator/runtime/alpha',
            'botProfile' => 'example-profile',
            'allowedProfiles' => ['example-profile'],
            'superAdminIds' => [],
        ],
    ],
    'deployment' => [
        'engineRoot' => '/srv/engine',
        'backupRoot' => '/private/operator/rollback',
        'routes' => ['tenant-alpha' => '/srv/public/bots/alpha'],
        // Optional data-dependent checks explicitly enabled for each instance.
        'checks' => ['tenant-alpha' => ['cli_babymetal_feed.php']],
    ],
];
```

Profile packages contain trusted `profile.php` and prompt/onboarding text assets.
They define title, mention/alias patterns, module capabilities, feature defaults,
activation behavior, optional keyword replies/reaction prompts and locale-key
mapping. They live outside version control. Generic neutral behavior is available
without a persona package. Unknown profile IDs fail closed; profiles are discovered
from the configured external root, never from a source-code allowlist.

Locale catalogues in the configured external root override generic engine text.
Registration/developer notice recipients, discovery/profanity/unrestricted chat
scopes, alert destinations and optional live-smoke destinations are config fields,
not hardcoded account IDs. Runtime policy tables remain the operational authority
where already enabled; this transition must not reset them.

## Request and worker routing

One canonical engine and dependency tree serve every route. Generated adapters
select their external config shim, change to the canonical working directory and
execute its script. Compatibility class/resource paths reference the same physical
files through symlinks, never independent installed copies.

Selection is trusted deployment input, never message text, usernames, query
parameters or update JSON. Existing webhook URLs and secret validation remain.
CLI can select any registered identity via `BOT_ID` with the external registry:

```sh
BOT_PLATFORM_CONFIG_FILE=/private/operator/registry.php BOT_ID=tenant-alpha php cli_bot_guard.php
BOT_PLATFORM_CONFIG_FILE=/private/operator/registry.php php cli_platform.php --all cli_migrate.php
BOT_PLATFORM_CONFIG_FILE=/private/operator/registry.php php cli_platform.php --check cli_social_claim_smoke.php
```

`--all` enumerates registry records. `--check` runs only for identities whose
external check list enables that task; a new empty bot need not contain historical
social claims. Unknown IDs, duplicate routes/database namespaces and ambiguous
BOT_ID plus BOT_CONFIG_FILE fail closed. One PHP process owns one immutable bot
configuration. Cron explicitly pins that config; detached cleanup workers retain
it and clear BOT_ID to avoid ambiguous inherited selection.

Every bot owns its runtime directory, logs, queues/locks, media and database
namespace. Shared code never implies shared tenant state. Do not infer identity
from a current working directory or a class's canonical filesystem location.

## Transition and verification

1. Snapshot existing effective identities, tokens/webhook fingerprints, policies,
   settings, rules, runtime locations and cron. Stage external profiles/catalogues
   and the registry privately before deleting in-repository persona packages.
2. Run candidate lint/regression tests. The topology test creates **20 arbitrary
   registry-only instances**, provisions routes, checks distinct selectors and
   worker identity, media preservation, idempotence and one physical code tree.
3. Wait for source CI, then deploy through the normal pipeline. Its registry
   path and production URL are external CI variables; its target list is dynamic.
   Dependencies publish once. Schema migrations and readiness checks enumerate
   all instances, with source helpers published before dependent code.
4. The installed `cli_single_deployment.php` defaults to a read-only plan.
   `--apply` generates secondary adapters, privately archives old source and
   installs canonical compatibility links. It is lock-protected and restart-safe.
   It does not change Telegram webhook registrations or publish messages. Existing
   runtime/media directories remain untouched. The external backup path must be
   private, outside the document root and all public routes.
5. Inspect the actual topology and private backup. Run installed regressions once
   against shared code plus per-instance identity/policy/database/HTTP checks.
   Wrong webhook secrets must fail. Compare settings, rules, private notification
   recipient, model/activation policy and unrelated cron entries with baseline.
   Remove retired canonical persona assets only after verifying private copies.

Adapters publish first; directory-to-link conversion has a short filesystem gap.
This is not a whole-platform atomic release. Use low traffic, inspect errors, and
rerun the provisioner after a recoverable interruption. No old source is destroyed.

## Onboarding and later deployments

Create an external registry record with unique database prefix/runtime directory,
a route and optional external profile. Provision with the same generic command;
apply migrations to that identity and verify its endpoint. Token registration is
an explicit separate operational action, never a synthetic test publication.

Later engine deployments target the canonical installation only. Per-instance
checks/migrations are not separate code deployments. Never run old scripts that
rsync application source into generated secondary endpoints; those paths now
contain adapters and symlinks. Re-run the generic provisioner when adding new
executable entrypoints or new external registry records.

## Rollback

Retain the external registry/profile backup, pre-release canonical source and
printed timestamped legacy-source archives. Stop conflicting deployment work.
Prefer repairing an interrupted provisioner and rerunning it; correct adapters and
links are skipped. To restore old independent layouts, replace secondary symlinks
with their archived originals before copying anything: never copy recursively
through a canonical symlink. Restore the previous canonical code and config shims,
without changing runtime data or private credentials. Restore only owned cron
entries from baseline and preserve unrelated jobs. Verify every endpoint, identity,
policy and queue. No schema rollback is required for this transition.

### Nested public endpoints

`public-entrypoints.json` is the engine's generic web API manifest, not a bot list.
Every declared nested PHP endpoint receives a fixed-identity route adapter too;
its non-executable assets remain canonical symlink references. In particular,
administrative log APIs must never select an instance from their canonical
`__DIR__`, which would bind all secondary URLs to the primary config. The
20-instance integration regression exercises both root and nested endpoints.
