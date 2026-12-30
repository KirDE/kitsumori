# KitsuMori repository and deployment

## Migration and history

The target repository is [KirDE/kitsumori](https://github.com/KirDE/kitsumori).
Keep branch names when sanitizing history. Rewriting commits changes their IDs.
Use the sanitized history as the base for new work. Never merge or force-push
unsanitized history back into GitHub.

Keep the [retired migrations](single-deployment-migration.md#retired-migrations)
byte-for-byte identical wherever those versions occur. The repository rename
leaves the PHP namespace, storage keys and deployment configuration unchanged.

The original private GitLab project remains an audit/reference source. Do not
publish it or mirror its old objects into another repository. Historical API
keys must be replaced through the corresponding provider; scrubbing Git does
not revoke a key. No key values belong in issues, logs, commits or this document.

## Actions

`.github/workflows/engine.yml` replaces the GitLab pipeline. Pull requests run
PHP 8.4 lint, the engine suites (including the real Qdrant service),
and Gitleaks over all fetched refs plus a separate redacted stdin scan of all
commit messages. Action revisions and the downloaded scanner
are pinned by commit/checksum. `scripts/ci-tests.sh` is the shared test inventory.
Add PHP regression tests under `tests/test_*.php` and list each with a separate
`php tests/test_example.php` command in the script. Its `--check` mode checks
the inventory against Git. Use `--mariadb` only with a disposable test database
configured through the workflow's `TEST_MARIADB_*` variables.
The legacy `.gitlab-ci.yml` is retained for reference, not the active release path.

The test job uploads only locked Composer dependencies for its exact commit.
Production accepts `main` only, runs after all three required jobs, and serializes
deployments without cancellation. After acquiring the deployment lock, each job
checks the live `main` SHA and skips every deployment step if superseded. PRs, arbitrary branches and fork workflows do
not receive production environment secrets. Workflow tokens are read-only.

## Production environment

Environment `production` allows deployment from branch `main` only. It stores:

- `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_PATH`
- `DEPLOY_SSH_KEY`, `SSH_KNOWN_HOSTS`
- `BOT_PLATFORM_CONFIG_FILE`, `PRODUCTION_URL`

Values are transferred through secret-setting stdin, never committed or printed.
The existing approved production SSH identity is preserved during migration;
no additional server account, privilege or network exposure is introduced.
Before deploying the default LibreGet mode, install the
[shared CLI bundle and dependencies](downloader-api.md#linux-installation-and-smoke-test).
The deployment helper checks both PHP environments before replacing the engine.
The host key is pinned; deployment must not use unauthenticated `ssh-keyscan`.
Provider keys and bot tokens remain only in the external operator configuration.
An unused legacy CI-only API-key variable is intentionally not copied.

The workflow archives the exact commit plus tested dependencies, uploads with
mode 600, and invokes the existing `cli_deploy_package.php` writer-fenced shared
engine deployment. The external registry, shared runtime, database, webhook
identity partitions, activation, settings and common scheduler are unchanged.
`cli_ci_health.php` checks every configured webhook and authenticated empty-update
HTTP response without publishing messages or replaying moderation. Unauthenticated
webhook requests must remain denied (HTTP 403).

Reconciliation and health compare the webhook URL and the effective Telegram
update set for each bot. Order and duplicate names have no effect. An absent
configuration value selects the engine subscriptions. An explicit empty list
requests [Telegram defaults](https://core.telegram.org/bots/api#webhookinfo),
also represented by an omitted list in `getWebhookInfo`. Reconciliation keeps
pending updates and confirms registration before recording the fingerprint.
If the reported list still differs, the scheduler reports the failure and
waits 15 minutes before repeating the same repair. Health checks still inspect
every bot and report aggregate failure categories without tokens or URLs.

The deployment helper writes the root `.htaccess`. It denies every PHP file whose
name is not listed in `public-entrypoints.json`, and all files whose names start
with a dot. To publish a new script, add it to that list. The rules only deny, so
an additional restriction such as `log-viewer/.htaccess` keeps working.
`cli_ci_health.php` fails if the web server still answers for an internal script.

The root `.htaccess` begins with the deployed `BOT_PLATFORM_CONFIG_FILE`
directive. If the web server omits this variable for nested PHP requests,
the runtime reads that directive before considering any legacy configuration.
The viewer uses the same external `shared.logViewerPassword` and
`shared.runtimeRoot` for authentication and access to logs.

## PHP version

The engine needs PHP 8.4.1 or newer. The version is set in several places:
`composer.json` (`require` and `config.platform`, which keeps Composer and Dependabot
from choosing packages that the server cannot run), the workflow, and the server,
where the command line and the website have separate settings.

Before it changes anything, the deployment helper compares both server versions and
the installed extensions with the `composer.json` of the package. It stops if they do
not fit. To check the website, it briefly creates a `runtime-check-*` directory with a
script that reports only the PHP version and missing extensions.

To move to a new PHP version:

1. Install it in Plesk with the extensions from `composer.json` and `pdo_mysql`.
2. Switch the website to it and check that the bots answer. The deployed release
   must support both versions.
3. Merge the change. The deployment uses the new command-line PHP and rewrites the
   scheduler entry.

## Retiring deleted files

The first deployment records the installed package, including vendor files, in
the shared runtime's private `data/release-files.json`. It leaves untracked files
alone. Subsequent deployments remove files missing from the new archive only
when their paths and SHA-256 digests still match that inventory. The helper
skips links, operator configuration, access rules and runtime directories.
It updates the inventory under the maintenance lock before running migrations
so that a corrective release can also retire files from a failed rollout.

## Repository protection

- `main` accepts changes only through pull requests that are up to date and have
  green `lint`, `tests` and `secret-audit` checks. This includes administrators.
  Force pushes and deletion are blocked, and review threads must be resolved.
- Secret scanning with push protection, private vulnerability reporting and
  Dependabot alerts and updates are enabled. See [SECURITY.md](../SECURITY.md).

## Cutover and recovery

Keep GitLab CI available until a GitHub `main` deployment is green and installed
source hashes, webhook health and operator-config/common-cron digests match the
acceptance evidence. Then disable GitLab pipelines and mark the source project
as the read-only legacy location. Never run both providers as competing automatic
release owners. Retain source issues/MRs/pipeline history in GitLab; no open MR
was outstanding at migration. This is a source/CI migration, not a data restore.

For a failed rollout, preserve the maintenance fence and inspect the exact job
and deployment helper state. Repair forward or redeploy a known sanitized commit
with passing checks. Do not restore old databases or runtime files merely because
the source hosting changed. Re-enable GitLab CI only as an explicit recovery
operation after ensuring no competing GitHub deployment is active.
