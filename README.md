# KitsuMori

KitsuMori is a PHP engine for running multiple Telegram bots from one deployment.
Bots share a webhook URL, an external configuration file, a scheduler and a set
of database tables. Each bot keeps its own history and settings under `bot_name`.
See [Single deployment migration](docs/single-deployment-migration.md) for setup
and the [migration checksum policy](docs/single-deployment-migration.md#retired-migrations).

## Why "KitsuMori"

The name joins two Japanese words: *kitsune* (狐), fox, and *mori* (森), forest.

**The fox** is the bot. In Japanese folklore, foxes are clever, playful and able
to change their shape. White foxes also serve Inari as messengers. A bot here
does much the same: it carries messages, helps, jokes, and takes on the character
that suits its chat.

**The forest** is the platform. Many foxes live in it, each with its own name,
character and memory. They share the same ground: one engine, one webhook, one
database. What helps the forest helps every fox, but no fox reads another's
memories.

The first fox was made for a BABYMETAL fan chat, where the fox sign is a greeting
and the Fox God is part of the story. The forest grew from there. It is now open
to any group that wants a companion rather than just another command menu.

Three principles follow from the name:

- **One forest, many foxes.** Shared code never contains the identity of a single bot.
- **Every fox keeps its own trail.** History, settings and memory stay separate for each bot.
- **A guest in the group.** The people in a chat decide what the fox may do there.

## Per-chat settings

Use `/chatsettings` in the target chat. Current Telegram administrators/owners
and bot super administrators listed under `superAdminIds` in the external configuration may
manage that chat. Every button press rechecks authority and binds the panel to
its actual chat. Existing `/settings` remains a separate bot-wide permission tool.

In groups and supergroups, only the initiator sees `/settings` replies,
`/chatsettings` panels (including antispam rules), and manual `/spam` results.
The bot uses [Telegram ephemeral messages](https://core.telegram.org/bots/api#ephemeral-messages-and-commands)
and never retries these replies publicly. For ordinary group commands, the bot
needs administrator status to send them. Telegram can drop ephemeral messages,
especially for offline users. Command visibility and private chats are unchanged.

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

## Optional BABYMETAL feed

The feed collector runs for enabled profiles. It gathers fresh
YouTube, Google News, Bing News, and web mentions and publishes them through
the configured bot.

Run it from CLI (normally every ten minutes):

```bash
php cli_babymetal_feed.php
php cli_babymetal_feed.php --dry-run
php cli_babymetal_feed.php --prime # seed current results without publishing
```

Configure the destination with `babymetalFeedChatId` in the external configuration.
Optional keys include `babymetalFeedState` and `botApiHost`. Deduplication is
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

The project repository is [KirDE/kitsumori](https://github.com/KirDE/kitsumori).
See [GitHub migration and deployment](docs/github-deployment.md) for the CI,
production environment, secret handling, history rewrite and cutover contract.

### Chat language and translation catalogues

`/chatsettings` → Language selects Russian (`ru`), English (`en`) or Spanish (`es`) for the current chat. Access requires a live Telegram administrator/owner role in that chat or membership in configured `superAdminIds`. Existing/unconfigured chats retain Russian. Language changes use the same revision check and audit trail as feature switches; they do not alter feature states, quotas, permissions, or moderation counters.

Translations live in `translations/<locale>/<domain>.php`, returning arrays of stable message IDs. Symfony Translation 7.4 and PHP `ext-intl` format ICU MessageFormat templates. Use complete sentences with named parameters, not translated sentence fragments. `Bot::t(key, parameters, destinationChatId)` formats text; `Bot::th(...)` also escapes string parameters for Telegram HTML. Already-safe markup parameters require `t()`, never double escaping. Pass the actual destination for cross-chat/background sends. Never translate arbitrary messages inside the transport layer.

To add a language, extend `Localization::LANGUAGES` and `LANGUAGE_NAMES`, then add every domain/key with identical placeholders. CI checks catalogue parity, ICU validity, Russian plurals, authorization, stale/cross-chat buttons, persistent settings/audit, background notices, prompt propagation and unchanged source/protocol data. Missing translations use Russian and produce a key-only diagnostic without message contents.

Conversational AI requests keep one canonical task prompt and append an allowlisted destination-language instruction through `AiModule`, including structured, history, media and fallback-provider paths. Explicit user language requests and translation targets override the default. User input/history, JSON keys/enums, paths, code and protocol markers remain unchanged. Image generation/editing prompts are not rewritten. `/t` without a target uses the chat language; an explicit target remains authoritative.

Migration `016_chat_locale.sql` widens audit values to retain historical boolean `0`/`1` values and new locale strings. Deployment checks `intl` and stages locked Composer dependencies before publishing dependent helpers/catalogues or application code. No translation API is called for fixed bot messages.

### Learned antispam

An administrator of the current group (or a configured bot superadmin) can reply `/spam` to a member's message. The bot verifies its ban/delete rights and the target's current Telegram role, persists the decision, deletes the message and stores a chat-scoped rule. A ban requires less than 24 hours of acquaintance or fewer than 20 authored messages to the bot. Unknown or invalid acquaintance times leave the message-count condition in effect. Administrators/owners, configured superadmins and the bot itself are protected. Anonymous/channel senders cannot be reliably attributed to a member and are explicitly unsupported. `/spam` edits never execute moderation commands.

`/chatsettings` includes **Learned antispam**, **Similar spam messages** (exact-only when off), and **Antispam rules**. Rules have paginated sample/detail views, outcome counters, enable/disable controls and revision checks. `/unspam <16-character rule ID>` disables only the current chat's rule and cancels pending effects, without automatically unbanning anyone. Settings, rules and moderation outcomes have separate audit trails. No archive scan runs when enabling a feature or a rule. Optional private moderation diagnostics use the database-owned `spam_debug_recipient` (positive private user ID, zero/off by default). Each confirmed deletion queues a notice with the original text, author and reason for applying or skipping a ban. When the bot applied a ban, the recipient can use **Undo ban** if they are still a source-chat administrator or a configured bot superadmin. Undo keeps the learned rule active and records who lifted the ban. Delivery has independent bounded retries and per-part progress. Disabling diagnostics cancels pending private notices.

Matching is deterministic and versioned, not an LLM or broad semantic-topic classifier. Exact matching retains NFKC/case/zero-width/punctuation normalization and complete text/contact/media fingerprints. Similarity also works on short templates and existing rules without re-training: compare distinct content tokens and character trigrams, allowing reordered words, changed amounts and narrow Russian suffix variations. At least three shared content stems and 0.72 token-Dice / character-trigram-Dice overlap are required; URLs, contacts, numbers and stopwords do not count as shared content. Similarity is bounded to 300 tokens and requires at least a 0.55 content-token count ratio. Tiny samples remain exact-only. Changed negation is excluded. Any nonempty administrator-labelled text can train an exact rule; quoted samples and bare common hosting domains remain unusable. Telegram blockquotes, warning prefixes and explicit discussion prefixes are protected. Media uses exact `file_unique_id`, not perceptual similarity. Rule hashes, enabled states and activation dates are preserved; the existing similar-message switch still controls all inexact matches. At most 250 rules can be active per chat.

With similar-message detection enabled, unmatched text additionally uses semantic comparison against this chat's previously active administrator-labelled examples. This AI fallback uses the inexpensive `gpt-6-luna` model, independent of the conversational model. It runs **only when the bot has known the author for less than 24 hours OR received fewer than 20 authored messages from them**, counting the current message once and across this bot's chats. Established authors with at least 20 messages bypass AI; ordinary deterministic checks still apply. Migration `022_spam_user_messages.sql` indexes the bounded message-count lookup.

A structured decision must identify a supplied prior rule, clear unsolicited abuse, and confidence >=0.90; ordinary discussion, questions and warnings are not matches. Inference is not a guarantee of zero false positives. HTTP runs outside the chat lock with a short durable lease. API failures/refusals retry through the existing minute worker without banning; large rule sets are processed in bounded batches. Edited messages, disabled/revised rules, settings and author eligibility are revalidated before effects. No rules learned after arrival are considered, and enabling the feature does not replay history. Semantic matches use the same ban eligibility check as the AI check and record ban and deletion independently.


New messages are checked before ordinary message deduplication, rewards, downloads and AI. Real content edits are checked after the existing unchanged/reaction-only edit filter, before edit-history insertion and dispatch. A newest-version ledger cancels automatic pending effects when a message is corrected and rejects out-of-order older deliveries. Rule/feature activation epochs exclude old updates. Disabling antispam, fuzzy matching or a rule cancels the corresponding pending actions under the shared chat lock. Successful ban/delete effects are recorded independently; retries preserve partial completion, honor Telegram `retry_after`, recheck current target/self roles and stop after bounded attempts. Unknown roles never justify a ban.

Migration `017_learned_antispam.sql` creates isolated rule, rule-audit, moderation-event and newest-message-version tables. The existing marked minute worker (`cli_bot_guard.php`) also processes pending antispam work and expires seven-day version fingerprints; no additional cron entry is installed. Incoming automatic updates older than 48 hours are ignored. The worker never scans old messages or retroactively removes participants.

CI includes `scratch/test_antispam.php`: exact/fuzzy/negative/quote/media cases, current-chat roles and bot capabilities, command/update idempotency, stale/cross-chat controls, corrected/out-of-order edits, feature/rule disable and reenable, durable restart/retry/partial effects, independent-process locking and isolated MySQL temporary-table acceptance. No synthetic live bans or Telegram test publications are required for verification.

## Deployment architecture

See [Single deployment migration](docs/single-deployment-migration.md) for bot routing, worker identity, rollout, verification and rollback.

## Delayed response cleanup

A summary covers at most the newest 1,000 messages and 200,000 characters of the
requested range, and says so when older messages were left out. Each user can
request one summary per chat every 60 seconds.

Summary replies (`/s`, `/summary`) expire after ten minutes through the shared
private durable message-cleanup queue. Every acknowledged part is scheduled;
the existing common worker recovers deletions without requiring another message
in that chat. Cleanup survives process restarts, checks bot identity, and retains
failed attempts with bounded retries. Existing short-delay callers use the same
queue. Legacy cache deletions remain readable but no new tasks use their two-hour
TTL. No additional cron or per-bot runtime is needed.
