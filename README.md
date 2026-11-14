# Kobametal Bot

## Thematic instances

The shared runtime supports Koba and PMN-I2/Ingress profiles, explicit module
packages, isolated instance storage and revisioned per-group theme assignment.
PMN device activation applies only to private chats; groups work without a code.
See [thematic bot architecture and rollout](docs/thematic-bots.md).

## Per-chat settings

Use `/chatsettings` in the target chat. Current Telegram administrators/owners
and bot super administrators listed in `config.php` under `superAdminIds` may
manage that chat. Every button press rechecks authority and binds the panel to
its actual chat. Existing `/settings` remains a separate bot-wide permission tool.

```php
'superAdminIds' => [123456789], // Telegram user IDs, not usernames or chat IDs
```

Deployment migrates the existing two code-defined administrators into this key
only when it is absent. Existing explicit values, including an empty list, are
never replaced. Config updates are atomic with private backups; no credentials
are printed. Runtime super-administrator authority comes from this config key.

The Russian-only panel currently controls bot admission protection and separate
Spotify, Instagram, YouTube, TikTok, and Facebook download switches. Language
selection/translations and learned `/spam` rules are not implemented in this release.
New chats preserve previous behavior: admission protection and the general media
downloader default on; Spotify defaults on in the two original BABYMETAL groups
and super-administrator private chats, off elsewhere until explicitly enabled.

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



## Getting started

To make it easy for you to get started with GitLab, here's a list of recommended next steps.

Already a pro? Just edit this README.md and make it your own. Want to make it easy? [Use the template at the bottom](#editing-this-readme)!

## Add your files

- [ ] [Create](https://docs.gitlab.com/ee/user/project/repository/web_editor.html#create-a-file) or [upload](https://docs.gitlab.com/ee/user/project/repository/web_editor.html#upload-a-file) files
- [ ] [Add files using the command line](https://docs.gitlab.com/ee/gitlab-basics/add-file.html#add-a-file-using-the-command-line) or push an existing Git repository with the following command:

```
cd existing_repo
git remote add origin https://gitlab.com/kirillde/kobametal-bot.git
git branch -M main
git push -uf origin main
```

## Integrate with your tools

- [ ] [Set up project integrations](https://gitlab.com/kirillde/kobametal-bot/-/settings/integrations)

## Collaborate with your team

- [ ] [Invite team members and collaborators](https://docs.gitlab.com/ee/user/project/members/)
- [ ] [Create a new merge request](https://docs.gitlab.com/ee/user/project/merge_requests/creating_merge_requests.html)
- [ ] [Automatically close issues from merge requests](https://docs.gitlab.com/ee/user/project/issues/managing_issues.html#closing-issues-automatically)
- [ ] [Enable merge request approvals](https://docs.gitlab.com/ee/user/project/merge_requests/approvals/)
- [ ] [Set auto-merge](https://docs.gitlab.com/ee/user/project/merge_requests/merge_when_pipeline_succeeds.html)

## Test and Deploy

Use the built-in continuous integration in GitLab.

- [ ] [Get started with GitLab CI/CD](https://docs.gitlab.com/ee/ci/quick_start/index.html)
- [ ] [Analyze your code for known vulnerabilities with Static Application Security Testing (SAST)](https://docs.gitlab.com/ee/user/application_security/sast/)
- [ ] [Deploy to Kubernetes, Amazon EC2, or Amazon ECS using Auto Deploy](https://docs.gitlab.com/ee/topics/autodevops/requirements.html)
- [ ] [Use pull-based deployments for improved Kubernetes management](https://docs.gitlab.com/ee/user/clusters/agent/)
- [ ] [Set up protected environments](https://docs.gitlab.com/ee/ci/environments/protected_environments.html)

***

# Editing this README

When you're ready to make this README your own, just edit this file and use the handy template below (or feel free to structure it however you want - this is just a starting point!). Thanks to [makeareadme.com](https://www.makeareadme.com/) for this template.

## Suggestions for a good README

Every project is different, so consider which of these sections apply to yours. The sections used in the template are suggestions for most open source projects. Also keep in mind that while a README can be too long and detailed, too long is better than too short. If you think your README is too long, consider utilizing another form of documentation rather than cutting out information.

## Name
Choose a self-explaining name for your project.

## Description
Let people know what your project can do specifically. Provide context and add a link to any reference visitors might be unfamiliar with. A list of Features or a Background subsection can also be added here. If there are alternatives to your project, this is a good place to list differentiating factors.

## Badges
On some READMEs, you may see small images that convey metadata, such as whether or not all the tests are passing for the project. You can use Shields to add some to your README. Many services also have instructions for adding a badge.

## Visuals
Depending on what you are making, it can be a good idea to include screenshots or even a video (you'll frequently see GIFs rather than actual videos). Tools like ttygif can help, but check out Asciinema for a more sophisticated method.

## Installation
Within a particular ecosystem, there may be a common way of installing things, such as using Yarn, NuGet, or Homebrew. However, consider the possibility that whoever is reading your README is a novice and would like more guidance. Listing specific steps helps remove ambiguity and gets people to using your project as quickly as possible. If it only runs in a specific context like a particular programming language version or operating system or has dependencies that have to be installed manually, also add a Requirements subsection.

## Usage
Use examples liberally, and show the expected output if you can. It's helpful to have inline the smallest example of usage that you can demonstrate, while providing links to more sophisticated examples if they are too long to reasonably include in the README.

## Support
Tell people where they can go to for help. It can be any combination of an issue tracker, a chat room, an email address, etc.

## Roadmap
If you have ideas for releases in the future, it is a good idea to list them in the README.

## Contributing
State if you are open to contributions and what your requirements are for accepting them.

For people who want to make changes to your project, it's helpful to have some documentation on how to get started. Perhaps there is a script that they should run or some environment variables that they need to set. Make these steps explicit. These instructions could also be useful to your future self.

You can also document commands to lint the code or run tests. These steps help to ensure high code quality and reduce the likelihood that the changes inadvertently break something. Having instructions for running tests is especially helpful if it requires external setup, such as starting a Selenium server for testing in a browser.

## Authors and acknowledgment
Show your appreciation to those who have contributed to the project.

## License
For open source projects, say how it is licensed.

## Project status
If you have run out of energy or time for your project, put a note at the top of the README saying that development has slowed down or stopped completely. Someone may choose to fork your project or volunteer to step in as a maintainer or owner, allowing your project to keep going. You can also make an explicit request for maintainers.

### Chat language and translation catalogues

`/chatsettings` → Language selects Russian (`ru`), English (`en`) or Spanish (`es`) for the current chat. Access requires a live Telegram administrator/owner role in that chat or membership in configured `superAdminIds`. Existing/unconfigured chats retain Russian. Language changes use the same revision check and audit trail as feature switches; they do not alter feature states, quotas, permissions, or moderation counters.

Translations live in `translations/<locale>/<domain>.php`, returning arrays of stable message IDs. Symfony Translation 7.4 and PHP `ext-intl` format ICU MessageFormat templates. Use complete sentences with named parameters, not translated sentence fragments. `Bot::t(key, parameters, destinationChatId)` formats text; `Bot::th(...)` also escapes string parameters for Telegram HTML. Already-safe markup parameters require `t()`, never double escaping. Pass the actual destination for cross-chat/background sends. Never translate arbitrary messages inside the transport layer.

To add a language, extend `Localization::LANGUAGES` and `LANGUAGE_NAMES`, then add every domain/key with identical placeholders. CI checks catalogue parity, ICU validity, Russian plurals, authorization, stale/cross-chat buttons, persistent settings/audit, background notices, prompt propagation and unchanged source/protocol data. Missing translations use Russian and produce a key-only diagnostic without message contents.

Conversational AI requests keep one canonical task prompt and append an allowlisted destination-language instruction through `AiModule`, including structured, history, media and fallback-provider paths. Explicit user language requests and translation targets override the default. User input/history, JSON keys/enums, paths, code and protocol markers remain unchanged. Image generation/editing prompts are not rewritten. `/t` without a target uses the chat language; an explicit target remains authoritative.

Migration `016_chat_locale.sql` widens audit values to retain historical boolean `0`/`1` values and new locale strings. Deployment checks `intl` and stages locked Composer dependencies before publishing dependent helpers/catalogues or application code. No translation API is called for fixed bot messages.

### Learned antispam

An administrator of the current group (or a configured bot superadmin) can reply `/spam` to a member's message. Koba verifies its ban/delete rights and the target's current Telegram role, persists the decision, bans the author only when known to this bot for less than 24 hours (otherwise delete-only), deletes the message and stores a chat-scoped rule. Administrators/owners, configured superadmins and Koba itself are protected. Anonymous/channel senders cannot be reliably attributed to a member and are explicitly unsupported. `/spam` edits never execute moderation commands.

`/chatsettings` includes **Learned antispam**, **Similar spam messages** (exact-only when off), and **Antispam rules**. Rules have paginated sample/detail views, outcome counters, enable/disable controls and revision checks. `/unspam <16-character rule ID>` disables only the current chat's rule and cancels pending effects, without automatically unbanning anyone. Settings, rules and moderation outcomes have separate audit trails. No archive scan runs when enabling a feature or a rule. Optional private ban diagnostics use the database-owned `spam_debug_recipient` (positive private user ID, zero/off by default). After a newly performed ban AND confirmed deletion, the bot queues a private notice with the original text and author identity. Delivery has independent bounded retries and per-part progress; a failed notification never repeats moderation. Disabling diagnostics cancels pending private notices.

Matching is deterministic and versioned, not an LLM or broad semantic-topic classifier. Exact matching retains NFKC/case/zero-width/punctuation normalization and complete text/contact/media fingerprints. Similarity also works on short templates and existing rules without re-training: compare distinct content tokens and character trigrams, allowing reordered words, changed amounts and narrow Russian suffix variations. At least three shared content stems and 0.72 token-Dice / character-trigram-Dice overlap are required; URLs, contacts, numbers and stopwords do not count as shared content. Similarity is bounded to 300 tokens and requires at least a 0.55 content-token count ratio. Tiny samples remain exact-only. Changed negation is excluded. Any nonempty administrator-labelled text can train an exact rule; quoted samples and bare common hosting domains remain unusable. Telegram blockquotes, warning prefixes and explicit discussion prefixes are protected. Media uses exact `file_unique_id`, not perceptual similarity. Rule hashes, enabled states and activation dates are preserved; the existing similar-message switch still controls all inexact matches. At most 250 rules can be active per chat.

With similar-message detection enabled, unmatched text additionally uses semantic comparison against this chat's previously active administrator-labelled examples. This AI fallback uses the inexpensive `gpt-6-luna` model, independent of the conversational model. It runs **only when the bot has known the author for less than 24 hours OR received fewer than 20 authored messages from them**, counting the current message once and across this bot's chats. Established authors with at least 20 messages bypass AI; ordinary deterministic checks still apply. Migration `022_spam_user_messages.sql` indexes the bounded message-count lookup.

A structured decision must identify a supplied prior rule, clear unsolicited abuse, and confidence >=0.90; ordinary discussion, questions and warnings are not matches. Inference is not a guarantee of zero false positives. HTTP runs outside the chat lock with a short durable lease. API failures/refusals retry through the existing minute worker without banning; large rule sets are processed in bounded batches. Edited messages, disabled/revised rules, settings and author eligibility are revalidated before effects. No rules learned after arrival are considered, and enabling the feature does not replay history. Semantic matches use the existing independently recorded ban/delete path: authors known for 24 hours or more remain delete-only, even when eligible for AI because of low message count.


New messages are checked before ordinary message deduplication, rewards, downloads and AI. Real content edits are checked after the existing unchanged/reaction-only edit filter, before edit-history insertion and dispatch. A newest-version ledger cancels automatic pending effects when a message is corrected and rejects out-of-order older deliveries. Rule/feature activation epochs exclude old updates. Disabling antispam, fuzzy matching or a rule cancels the corresponding pending actions under the shared chat lock. Successful ban/delete effects are recorded independently; retries preserve partial completion, honor Telegram `retry_after`, recheck current target/self roles and stop after bounded attempts. Unknown roles never justify a ban.

Migration `017_learned_antispam.sql` creates isolated rule, rule-audit, moderation-event and newest-message-version tables. The existing marked minute worker (`cli_bot_guard.php`) also processes pending antispam work and expires seven-day version fingerprints; no additional cron entry is installed. Incoming automatic updates older than 48 hours are ignored. The worker never scans old messages or retroactively removes participants.

CI includes `scratch/test_antispam.php`: exact/fuzzy/negative/quote/media cases, current-chat roles and bot capabilities, command/update idempotency, stale/cross-chat controls, corrected/out-of-order edits, feature/rule disable and reenable, durable restart/retry/partial effects, independent-process locking and isolated MySQL temporary-table acceptance. No synthetic live bans or Telegram test publications are required for verification.

## Deployment architecture

See [Single deployment migration](docs/single-deployment-migration.md) for bot routing, worker identity, rollout, verification and rollback.
