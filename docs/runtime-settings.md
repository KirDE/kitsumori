# Database-owned operational policy

`bot_runtime_settings` holds non-secret operational settings keyed by storage
bot identity and destination chat ID. `chat_id=0` is the instance default. A
chat row overrides explicit fields; `modules` replaces the entire list, while
`features` and `ai` merge by key. Existing `bot_chat_settings` feature overrides
remain the highest-priority per-chat switches. Theme/persona, secrets and
physical runtime identity are separate from operational availability.

Policy fields:
- `modules`: installed module IDs to expose. Dependency validation is enforced.
- `features`: boolean defaults for the existing chat feature catalog.
- `ai`: `enabled`, `model` (`gpt-6-luna` or `gpt-6.3-astra`), `web_search`,
  `images`, `image_analysis`. Search and image permissions are independently
  configurable, not implicitly granted by selecting Astra. Legacy `gpt-6.1-sol` rows and the legacy
  `sol_chat_ids` list route to Astra without changing permissions.
- `activation_required`: whether private AI/device activation is required.
  Group chats never require device activation.

Run migration 020, then `php cli_runtime_settings.php --seed`. Seeding snapshots
existing operational policies, preserves destination Astra/web/image assignments
and moderation defaults, and adds summary/translation to all three bots. It
never copies credentials into the database and never replaces existing rows.
After successful seeding set private config `runtimeSettingsSource=database`.
Database outages, malformed settings or a missing default then fail closed; the
runtime does not silently fall back to file-defined capabilities.

Inspect with `--show --chat-id=0`. To replace a policy use:
`php cli_runtime_settings.php --file=policy.json --chat-id=0 --revision=N --actor=ID`.
The write validates the complete merged configuration, applies a revision CAS,
and records an audit event in the same transaction. Future admin interfaces must
use this repository and enforce their own authenticated administrator access.
No public administration UI is introduced. Direct SQL edits take effect on the
next request too, but operators should use the audited repository/CLI.

Configuration is read afresh for each webhook request/minute worker process;
there is no shared persistent policy cache. Changes require neither source edits
nor deployment. Available module classes remain a trusted code catalog, not
arbitrary PHP file paths or executable database content.

## Short learned spam samples

An administrator's explicit `/spam` report can train text of any length, including a single word. Short samples use the complete normalized text, contacts and media fingerprint; they do not match substrings or shared topics. Length, token and diversity thresholds apply only to fuzzy template matching. Quoted warnings, empty fingerprints, bare common hosting URLs, administrator exemptions, per-chat isolation, the active-rule cap and moderation retry policy remain unchanged.

Reporting a previously rejected short sample again refreshes its stored flags and enables the same rule ID with a new activation timestamp, subject to the cap. No inactive rules are enabled automatically and no historical automatic moderation is replayed.

## Channel-origin downloads

Optional boolean `downloads_from_channels` defaults to `true` for existing
policies. Set it to `false` in an instance's database policy to silently skip
all social/audio downloaders for channel senders, channel posts and automatic
channel forwards into discussions. Anonymous group admins and human messages
(including manual forwards) remain eligible. The check covers new/edited
messages, retry buttons and quota retries before any provider request. New
queued jobs store minimal source metadata; legacy jobs with unknown origin are
discarded when this restriction is active. Other bot instances are unchanged.
