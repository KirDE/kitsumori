# One invoker, one configuration, shared storage

## Contract

The repository is a universal engine. A deployment has exactly one code installation,
one HTTP invoker URL, one operator-owned bootstrap file outside the repository,
one common runtime directory, and one original family of database tables. Adding
an identity does not create directories, adapters, configuration files, tables,
prefixes, stores, cron entries or engine deployments.

```
Telegram bots ──same HTTPS URL──> index.php
                                  │ unique secret header -> platform registry
                                  │ immutable request identity
                                  ├─ common tables (bot_name)
                                  ├─ common runtime (scoped keys/queue records)
                                  └─ inline profile, prompts, translations
one minute cron ──> cli_platform.php --tick ──> shared jobs table / worker
```

The header `X-Telegram-Bot-Api-Secret-Token` is matched in constant time against
unique configured secrets. A username, update body, query parameter or untrusted
message cannot choose a bot. Missing/unknown secrets return 403. Invalid or
ambiguous configuration returns 503. Requests never switch identities mid-process.

## Single external configuration

Use `BOT_PLATFORM_CONFIG_FILE` in the web-server environment and global cron.
Never commit the file, put it in the public document root, or print its contents.
Restrict it to the service account. [Database settings and upgrades](platform-config.md)
describes the active version 3 bootstrap, editing settings and recovery. The
version 2 import format is also the resolved shape shared by all consumers.
It contains these sections.

- `shared`: service credentials, `dbName`, one `dbPrefix`, one `runtimeRoot`, migration
  gate/marker paths, and default jobs.
- `profiles`: arbitrary named profile records; prompt file contents are inline
  under `prompts`, keyed by their logical filename.
- `translations`: locale -> domain -> message catalogue, all inline.
- `bots`: arbitrary IDs with tokens, unique webhook secrets, immutable
  `storageBotName`, profile reference, model/policy defaults, destinations and
  optional job overrides. No per-bot path/prefix/host/resource roots.
- `deployment`: one `engineRoot`, private `backupRoot`, one `webhookUrl`.

Set `shared.dbName` explicitly. All SQL clients use the same `dbHost` (default
`localhost`), `dbPort` (default 3306), credentials and database. A custom port
on localhost uses TCP. A legacy registry with a migration gate and no `dbName`
can only reconnect if exactly one accessible database contains the prefixed
migration ledger and message archive. New or ambiguous installations require
the name. Each connection uses the configured PHP timezone. When MariaDB lacks
named timezone tables the session uses the current UTC offset at connection
time. Existing timestamps are preserved.

Keep `storageBotName` stable. It is the data partition key.
The original installation-wide table prefix may remain; it is not multiplied by
the number of bots. Runtime policy overrides remain in common tables by bot_name.
Profiles and translations are reusable entries in the same platform snapshot.

To add a bot, atomically edit this one file: add its record (and an inline profile
if required). The existing minute tick seeds its initial runtime policy, registers
the same webhook URL with its unique secret without dropping pending updates,
and schedules the shared default jobs. Supply `initialRuntimePolicy` explicitly
when defaults must not be derived from the configured profile. No manual schema,
filesystem, cron, provisioner or code step is needed. Validate configuration before
atomic replacement; duplicate identities or secrets are rejected.

For `runtimeSettingsSource=database`, the scheduler and the first authenticated
request use the same initialization path. A system write (actor 0) is permitted
only for the first bot-wide revision. The audit records that write. Existing
policies, activation settings and chat overrides survive later reconciliations.

## Data and background jobs

All bots use the original shared table family. Repository queries scope mutable
state, users, history, wallets, AI memory and moderation by `bot_name`. The feed
seen table uses `(bot_name, dedupe_key)`. Alerts have bot ownership as well as their
user reference. The platform job primary key is `(bot_name, job_key, slot)`.

The common runtime contains `images/`, `cache/`, `logs/`, `data/`, `temp/`.
Media filenames are allocated atomically, never overwritten on collisions.
Cache filenames include a bot_name hash. Cleanup JSON contains bot_name and each
worker processes only its own tasks. Worker mutexes have scoped filenames in the
same directory. Monthly application logs tag each entry with bot_name.

One global cron runs `cli_platform.php --tick`. The tick reports webhook errors
by bot and stage, continues registration for other bots and starts the queue
worker even if Telegram is unavailable. An explicit `--reconcile` checks all
registrations and exits nonzero on any failure so deployment checks can detect it.

The scheduler saves the last examined minute in each bot's `bot_state`. The
first tick starts with the current minute. Subsequent ticks check up to 60
missed minutes in the configured job timezone. For each bot and job, only
the latest matching slot remains pending. Earlier pending slots become
`cancelled`. A running task keeps its own slot until it exits.

The shared worker launches each task in a separate PHP process with `BOT_ID`
and the same configuration file. A job has up to three attempts with delays
of one and two minutes. A newer slot for the same script and arguments
inherits its pending retry budget and delay. An interrupted worker consumes
an attempt. Commands that may already have published output should exit with
`SharedPlatform::EXIT_UNSAFE_TO_RETRY` (70) to fail that slot immediately.
External delivery cannot be guaranteed exactly once after a process crash.

On terminal failure the worker writes a log entry and, when configured,
attempts one notice to `developerNoticeRecipient` for the affected bot.
It omits command arguments and transport errors. Rows marked `done`, `failed`
or `cancelled` expire after seven days. The maintenance lease fences HTTP and
CLI writers.

## New databases

Run `php cli_platform.php --schema` with the external registry and an empty
MariaDB database before starting workers. Migration 000 defines the nine
original tables, including the archive, edit history and wallet keys.
It only creates missing tables. The migration command uses the shared
connection before loading database policies. The normal reconciliation
step then seeds missing policies and checks webhooks.

CI runs the installation on MariaDB 11.4, inserts synthetic rows for
two storage identities and repeats the migration with those rows in place.
On an existing installation, migration 027 requires unique wallet owners
and ledger keys. Resolve any conflicts from a verified backup before
retrying a failed migration. No rows are automatically reconciled.

## Retired migrations

Versions 009 and 010 were one-time data changes. Their filenames remain the
migration keys. Each replacement contains one SQL comment, so a fresh install
records the new SHA-256 without touching bot state or messages.

`cli_migrate.php` checks the exact file bytes against the replacement digest
even on first use. For each of these two versions, the ledger may contain
either its original digest or its replacement digest. Existing rows keep their
checksum and application time. `SharedTableMerger` accepts the same two digests
for that version when comparing histories. All other applied migrations still
require an exact checksum match.

Keep the replacement files unchanged, including their LF line endings. On a
mismatch, verify the release files and migration ledger before retrying.
Never clear the ledger or rerun the retired operations. Run
`php tests/test_migration_checksums.php` to check compatibility offline.

## Transition from separate namespaces

1. Inventory all columns, keys, duplicate natural keys, auto-ID references, runtime
   files, policies, schedules and webhook settings. Preserve unconfigured historic
   bot identities already present in the original tables.
2. Take and verify a complete private SQL backup. Install writer leases on legacy
   entrypoints and stage an independent engine. Do not overwrite a legacy symlink.
3. Prepare the single version-2 configuration, keeping identities, tokens, policy,
   prompts, text and schedules unchanged. Precopy media into one runtime with a
   verified SHA-256 manifest and deterministic collision handling.
4. Pass exact-head tests/CI and deploy the new engine in staged mode while the
   old version-1 registry is active. Staging does not alter data or webhooks.
5. Enable maintenance, acquire the exclusive writer lease and drain pre-lease
   requests/workers. Take a fresh, verified, frozen backup before mutation.
6. Run shared schema migration once. Tag legacy unscoped feed/alert rows. Import
   source namespaces in a transaction using `SharedTableMerger`; never blindly
   `INSERT IGNORE`, renumber original IDs or sum cloned credit balances.
7. Source records are authoritative for natural-key overlaps; identical history
   and immutable ledger events are deduplicated. Conflicting ledger events abort.
   Remap user references, AI summary watermarks and known internal message
   references. Verify every imported non-ID column. Repeat-import must be stable.
8. Finish file deltas, tag cleanup/cache/log records, remap relative original-media
   paths and verify previously available files by hash. Preserve missing-file
   history without inventing replacements. Migrate completion markers to bot_state.
9. Activate the single config/environment, reconcile every real webhook to the
   identical URL with `drop_pending_updates=false`, and confirm Telegram settings.
   Replace only owned old cron lines with one platform tick; retain unrelated jobs.
10. Verify installed source hashes, database rows/references/policies, media,
    authentication and all configured identities. Release maintenance. After
    successful checks, retire old public folders, per-bot runtime/config assets and
    side-prefix tables. Retain recoverable private backups, not active stores.

Never replay historical moderation or publish synthetic Telegram test messages.
A passing source test or staged CI is not proof that production cutover is done.

## Rollback

Keep the exclusive gate/maintenance marker while recovering. Before writes resume,
restore the frozen database backup, original code/config/runtime and exact cron;
restore every original webhook URL/secret without discarding pending updates.
Validate before removing maintenance. After new production writes have resumed,
**do not restore an old SQL dump over them**: first back up current data and
reconcile post-cutover changes or repair forward under the same writer fence.
Private retired files and the file manifest support recovery; they are not live
per-bot stores. Never expose a backup under the public document root.

## Verification

CI runs the complete engine suite. `tests/test_single_deployment.php` creates
20 arbitrary identities in one file and exercises header routing, common table
keys, one URL, auto-registration, one scheduler and cleanup isolation.
`tests/test_shared_platform.php` exercises onboarding, webhook failures,
catch-up, overlapping ticks, retry limits and retention with a stubbed Bot API.
`tests/test_shared_table_merger.php` exercises overlapping IDs/natural keys,
ledger deduplication, reference/summary remapping, rollback and repeat imports.
Use temporary MySQL tables to rehearse actual source data without live writes.
Operational acceptance must also inspect installed artifact hashes, actual webhook
responses and frozen-backup/media verification receipts.

## Statistics delivery

Daily and monthly statistics are sent as fully visible ordinary Telegram HTML
messages. Long reports are split without collapse blocks or continuation buttons;
mention links remain attached to their names and notifications are not suppressed.
The daily job schedule/timezone is operator configuration, not engine code.

Bot API sends allow five seconds to connect and 30 seconds in total, or
180 seconds for uploads. There are at most three attempts. Explicit 429
responses can consume up to ten seconds of combined waiting. A lost
acknowledgement never triggers an automatic resend or a plain-text fallback.
Alert jobs report failed or partial delivery to the scheduler with exit 70.

### Annual Chat Wrapped

The CLI uses the same registry, worker identity, archive and chat settings.
No job is enabled by installing the code. Run `php tests/test_chat_wrapped.php`
for a self-contained SQLite, GD and fake transport test. Run
`php tests/test_chat_wrapped_stories.php` for local story selection and sources,
`php tests/test_chat_wrapped_coverage.php` for partial years, language
selection, participant credits and reaction ranking,
`php tests/test_chat_wrapped_dna.php` for phrase discovery and quote isolation,
and `php tests/test_chat_wrapped_ranking.php` for multilingual filtering,
word association and nested expressions.

For archive inspection, use the normal operator environment with
`BOT_PLATFORM_CONFIG_FILE`. These examples make no Telegram requests.

```sh
php cli_platform.php --all cli_chat_wrapped.php --dry-run --year="$YEAR"
BOT_ID="$INSTANCE" php cli_chat_wrapped.php --preview --chat="$GROUP" --year="$YEAR"
```

Dry run is the default. It prints one JSON record per candidate.
Preview also writes four to ten 1080 × 1080 JPEGs to the shared private `temp`
directory and reports their paths. **Only ordinary local `--preview` images
can contain excerpts from the chat.** Do not forward those images. Remove
the preview files after review. The JSON report and source index omit all
excerpts, and neither AI previews nor delivery enable excerpt lookup.
Both modes use normal platform bootstrap and require database access.
Negative archive IDs are candidates, so previews may include former groups.

The default year is the previous calendar year on the bot clock. An explicit
current year includes only the history available at execution time. Each
report uses the chat timezone, from January 1 inclusive to the next January 1
exclusive. Archive DATETIME values are interpreted in the configured bot
timezone, falling back to the PHP clock. Legacy clock changes and repeated
wall-clock minutes during a DST change cannot be recovered from DATETIME.

Counts reflect archived messages, including each photo in an album. The job
skips commands, service events, unknown types without a value, nonpositive
authors, the current bot and the Telegram system sender. Other bot accounts
cannot always be identified from historical rows. Replies count positive
reply references, including references to earlier years. The peak minute
is a clock minute. Ties use the earliest bucket. The card reports photos
in that minute separately. The text conversation record requires at least
two writers. Each group's settings select the locale with the configured
instance default as fallback. The report includes that locale and the
inclusive calendar span (`span_days`) between the first and last eligible
local dates. The cover compares active days with this span. If either year
boundary is missing (`partial`), the volume chart marks months outside the
observed interval with dashes and the bundled caption includes the dates. Custom
captions can include `{period}` alongside `{year}`. These dates do not
establish when a bot joined or whether the archive is complete.

The four overview cards are followed by up to six additional pages, depending
on the evidence. The bundled `wrapped` translation domain supports inline
overrides. The first caption indexes example messages by page number.

* GIF and sticker rankings read legacy and V1 media via
  `StringsHelper::extractStoredFileId`. Telegram v4 animation and sticker
  handles are grouped separately by the embedded 64-bit document ID.
  Rotating references and access hashes do not affect counts. Unsupported
  handles only contribute to the denominator. The card requires at least
  two sends of one identified document, reports coverage and notes ties.
  The first tied document supplies the example. The example links to the
  latest archived send. In a basic group without message links or a target
  topic the album can reply to that GIF. Deleted messages may be unavailable.
  No media is downloaded or reuploaded from history.
* Text and rich messages contribute contiguous expressions of two to six
  words, including fragments inside longer posts. Matching ignores case
  and horizontal whitespace. Punctuation, links, numbers and handles break
  runs. The scanner considers Latin and Cyrillic words up to 24 characters
  and expressions up to 48 characters, once per message. It keeps a local
  dictionary of word fingerprints and message frequencies in memory.
  Numeric token sequences and evidence are partitioned into temporary streams
  that spill to local temporary storage for larger archives. Streams close
  after ranking. There is no chronological admission cutoff.
* Shared words and expressions require three authors on at least three
  distinct days in total. Expressions need two distinct content words
  covering at least half the tokens. Multilingual filters reject common
  filler and dangling articles while allowing connectors inside a phrase.
  Ranking compares expression frequency with each word's message frequency
  in this group and year. Candidates need normalized pointwise mutual
  information of at least 0.15 and a geometric mean conditional frequency
  of at least 0.12. Content density, specificity and a capped bonus for
  distinct writers and days determine the order. The strongest version
  wins over nested variants even when their first and last sightings differ.
  Up to three expressions qualify. Empty slots are allowed.
  The first sighting does not establish authorship.
  The local timeline links to the first occurrence, pickup by another
  writer, the daily peak when informative, both sides of the longest gap
  and the last occurrence. Tied peaks are identified.
* With enough evidence the local preview replaces the volume and hourly
  plots with monthly keywords and Chat DNA. The latter shows recurring
  vocabulary, additional expressions and observed terms from the group's
  resolved profile `stats_words`. Monthly keywords and profile terms need
  two writers and two days. In multi-month archives a keyword must account
  for a larger share of its annual mentions in that month than the month's
  share of text messages. The required margin is a quarter of the smaller
  of the month's and remaining year's shares. Ranking also weighs writers
  and days. Months
  without evidence are omitted. Keywords reflect local usage. No other
  group is used as a reference. Only selected source messages in this bot, group and year
  are re-read to recover matching excerpts for the local images.
* Friendly awards require a unique leader with at least three occurrences.
  An author can receive one award. Only shortlisted first names from the
  current bot's user directory are used on cards. Missing names suppress
  that nomination. The first observed day is excluded from opening honours.
  The regular award counts distinct days with a contribution.
* Format leaders also require a unique lead with at least three messages.
  A peak minute can show up to three contributors and a remaining count.
  Other credits identify the first and last recorded media senders, the
  first observed use and return of a phrase, the authors on both sides
  of a delayed reply and the author of the reaction highlight. Missing names
  leave the underlying fact intact. Names appear only on the spoiler images.
  CLI reports, captions and the optional model request omit participant IDs
  and names.
* Social metrics require two different eligible authors and a parent in the
  same bot, group and year. Mutual replies require both directions.
  The longest chain counts messages. Reply gaps use local calendar dates.
  Reaction highlights count distinct other users with active reactions
  added that year. Ineligible posts are filtered before ranking. Title
  changes, pins, video chat starts and forum topic
  creations have separate event counts outside ordinary message totals.

Local editions rank the candidates for each three-row page before resolving
ties by count and key. A reply across at least 30 calendar days gets top
priority in conversations. A minute with text on 30 distinct days, or on
at least seven days covering half the active days, leads the events page.
Reply chains and exchanges take precedence over replies from one person
to one post. Service counts fill spare slots. Only selected rows contribute
links. Localized lines use observed counts and dates, with consecutive days
claimed only when every date in the range is present.

#### Optional AI editor

Dry runs and ordinary previews never contact a model. Publication and the
single-group `--preview-ai --chat="$GROUP"` mode can use one structured
request if an operator supplies the inline profile prompt
`prompts["chat_wrapped.txt"]`, the provider key, an enabled AI policy
and the chat's AI feature. AI previews make no Telegram requests but can
consume the configured `chat_wrapped` AI budget.

The editor receives anonymous metrics and candidate keys. The prompt should
explain how to prioritize unusual, well-supported observations in `order`
and choose section keys for lighthearted headings in `playful`. The ranking
determines page order and which three entries fit each social page.
Names, raw archive text, file handles, source links and Telegram identifiers
stay local. Tools and provider storage are disabled for this request.
Only validated keys can influence the output. All numbers, labels and
links are rendered locally. Missing settings, budget limits, errors and
invalid selections fall back to the deterministic edition. The preview
field `edited` records whether a selection was accepted.

**Publishing is explicit.** `--send` requires one negative `--chat` and
`--send-all` processes the selected bot's archive candidates. Each nonempty
report can only go to its source group or supergroup. The bot checks the
chat type and its current membership before uploading. The optional
`chatWrappedTopics` setting maps negative group IDs to positive integer
thread IDs. Totals cover all topics in the group. Each album item has
its own spoiler. Only the first item carries the HTML caption and source links.

For recurring delivery, the operator can enable one `shared.jobs.chat_wrapped`
entry with script `cli_chat_wrapped.php`, args `["--scheduled"]` and a schedule
and timezone chosen after the year has ended in all participating zones.
The existing tick runs the job for each configured bot. A bot override of
`false` disables the job, including queued work that has yet to start.

The unique `bot_state` key `chat_wrapped:<year>:<chat_id>` within each
`bot_name` reserves the album before upload. Bots that share a group have
independent reports and receipts. An explicit rejection releases the reservation.
An interrupted, partial or ambiguous upload leaves it pending for operator
review and blocks automatic resends. A confirmed single-group publication
also counts toward the annual run. Upload files are removed after the attempt.
Delivery failures exit with code 70 after processing the remaining groups.

### Shared music library

All profiles use one storage root at `shared.runtimeRoot/songs`. To keep existing
tracks available, list the authorized assets explicitly in each profile's
`songs` setting using the [settings editor](platform-config.md#resolution-and-management).
By default, unlisted files stay private. Use the same relative asset in
multiple profiles for deliberate sharing. Files stay in place across releases.

An example settings patch for a synthetic profile follows.

```json
[{"path":["profiles","example","songs"],"value":[
  {"id":"first","title":"Example title","asset":"Collection/First.mp3"},
  {"id":"second","title":"Another title","asset":"Second.flac"}
]}]
```

Use unique IDs of up to 80 ASCII letters, digits, underscores or hyphens,
starting with a letter or digit. Paths are relative to the songs root. Missing,
empty or unreadable files, duplicate IDs, symlinks, parent-directory references
and unsupported formats are excluded. The profile's available tracks supply
`/song`, `/psycho` and `/music` (also `/m`). A legacy list of plain string titles
still works for `/song` and `/psycho`. When moving to records, replace the whole
list. Plain strings mixed with records are ignored.

Playback accepts an exact track ID, a case-insensitive title fragment or an
empty request for a random track. For other lookups the model receives only
the current catalogue's IDs and titles. The selected ID and file must still
belong to the destination profile when the search completes.

#### Automatic additions

On a database-backed installation, the common scheduler can add new tracks to
one profile. Enabling this job authorizes **all current and future eligible
files** under the shared `songs` directory for that profile. All bots or chats
using that profile see the additions. Choose a dedicated profile when only one
bot should receive them. Start with an empty list or structured song entries.

Apply a settings patch like this one, replacing the example bot and profile.
The single argument must match the bot's default profile. A shared job is
rejected.

```json
[{"path":["bots","example","jobs","music_sync"],"value":{
  "script":"cli_music_sync.php","schedule":"*/5 * * * *","args":["library"]
}}]
```

The worker checks subdirectories every five minutes with this schedule.
It skips hidden files and directories, symlinks, empty files, and files
modified in the last minute. Upload to a temporary name and rename the
finished file to `.mp3` or `.flac`. The worker checks format, duration and
file stability before import. Titles come from filenames and version folders.
Existing records keep their titles and IDs. A scan without additions leaves
the database revision unchanged.

To preview the next scan, use the same environment as the scheduler and run
`BOT_ID=example php cli_music_sync.php library --preview`. Set the job to
`false` to stop future imports. Removing a file makes it unavailable for
playback and keeps its catalogue record. Renaming a file creates a new entry.
Removing only the record while leaving the file in place will reimport it.
