# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

KobaMetal Bot is a PHP Telegram bot (BABYMETAL-themed community bot) that receives Telegram webhook updates, dispatches them through a module system, and replies via a local Telegram Bot API server. It also has a small virtual-currency ("FoxCoin") economy, an admin log viewer web UI, and integrations with several third-party APIs (OpenAI/ChatGPT, Gemini, Perplexity, Spotify, Instagram/RapidAPI downloaders).

There is no build step — this is plain PHP served directly by a web server via `index.php`.

## Commands

- Install dependencies: `composer install` (PHP >= 8.3 required; requires ext-curl, ext-json, ext-pdo, ext-mbstring, ext-zlib, ext-libxml, ext-dom, ext-gd)
- There is no test framework (no PHPUnit) and no lint/build scripts configured in `composer.json`.
- "Tests" are ad-hoc manual scripts in `scratch/` (e.g. `scratch/test_bot.php`, `scratch/test_module_meme.php`, `scratch/test_gemini_query.php`). Run them directly with `php scratch/<script>.php`. Most of these bootstrap the bot by including `config.php` and `Bot.php` and feeding a synthetic Telegram JSON payload — follow the pattern already in an existing scratch script when adding a new one rather than inventing a new harness.
- To manually trigger a bot run against a live/test payload, `index.php` supports `?test=1`, which invokes `new Bot($message, -1009000000002)` against a hardcoded test chat ID.
- `config.php` is git-ignored and must exist locally (it holds live API keys/DB credentials — see "Configuration" below). Without it, nothing in the bot will run.

## Architecture

### Request flow

1. Telegram (or a local Bot API server at `http://127.0.0.1:8081`) POSTs an update to `index.php`, which instantiates `Bot`.
2. `Bot::__construct` loads `config.php`, wraps the raw POST body in `IncomingMessage` (`IncomingMessage.php`), and branches on `IncomingMessage::type` (`callback_query`, `edited_message`, `bot_command`, `text`, `emoji`, `rich_message`, or media types like `photo`/`voice`/`video`).
3. For normal messages: the message is deduped/recorded into `bot_messages`, the user is upserted via `Bot::register()`, `ChatActions` is instantiated, and all `Modules/*` classes are auto-registered via `Bot::registerModules()` (reflection + `glob()` over `Modules/*.php` — dropping a new `Module` subclass into that directory is enough to wire it up, no manual registration list needed).
4. `Bot::work()` is the central dispatcher: it runs `ChatActions` checks (combo/streak detection, profanity filter, emoji/keyword/string triggers) on every text message, then calls `Bot::dispatchToModules()` to match `/command` text (parsed by splitting on space or underscore) against each module's `getCommands()`, then gives every module a chance to passively handle the message via `Module::shouldHandle()` (used by e.g. `InstagramModule` and `SpotifyModule` to auto-detect links with no explicit command) and `Module::handlePassive()`/`handle()`.
5. `fastcgi_finish_request()` is called before the heavier `work()` logic runs, so Telegram gets an immediate HTTP response while processing continues in the background.

### Module system (`Modules/`)

- All modules extend the abstract `Modules/Module.php`, which defines: `getName()`, `getCommands()`, `getDescription()`, `handle()` (required), plus optional overridable hooks `preProcess()`, `shouldHandle()`, `isEnabledForUser()`, `handleCallback()`.
- Modules are looked up at runtime by name via `Bot::getModule('name')` (e.g. `$this->bot->getModule('ai')`, `$this->bot->getModule('wallet')`) rather than direct instantiation — cross-module calls go through this lookup.
- Passive (non-command) modules like `InstagramModule` and `SpotifyModule` implement `shouldHandle()` to detect URLs in message text/captions and don't register any slash commands.
- Callback-query (inline keyboard button) handling is dispatched through `Module::handleCallback()`, matched by a `callback_data` prefix convention (e.g. `retry_insta`, `retry_insta_N` for Instagram download retries).
- `Bot::$functions` is a legacy list of module keys used for permission/settings display — actual dispatch is driven by reflection over `Modules/`, not this array.

### Supporting classes (root namespace `kirde\KobametalBot`)

- `Bot.php` — the god object: Telegram send/edit/delete helpers, database access, permission checks, module registry, main dispatch loop.
- `IncomingMessage.php` — parses/normalizes the raw Telegram webhook JSON, detects message `type`, flattens `rich_message` payloads to plain text so downstream command parsing/passive-module checks don't need special cases.
- `ChatActions.php` — cross-cutting per-message checks: Russian profanity/mat regex detection (uses the `ai` module to rewrite offending messages and can deduct FoxCoins via the `wallet` module), combo/streak detection, emoji/keyword/string triggers, unknown-command suggestions.
- `Gemini.php`, `ChatGPT.php`, `Perplex.php` — thin API clients for the respective LLM providers, generally used from `AiModule`/`QuestionModule`/etc.
- `Instagram.php` / `Spotify.php` — download/lookup clients used by `InstagramModule`/`SpotifyModule` for carousels, reels, and Spotify link normalization (including short-link expansion).
- `Stats.php` — user/chat activity statistics.
- `BotAlerts.php` / `alerts.php` — admin alerting.
- `Eva.php`, `Hanabie.php`, `BabymetalSongs.php` — BABYMETAL/fan-content specific data and behavior.

### Helpers (`Helpers/`)

- `StringsHelper.php` — Telegram mention/HTML formatting, rich-message flattening, string truncation.
- `ApiRateLimiter.php` — static `throttle()` used to space out calls to rate-limited third-party APIs.
- `CacheHelper.php` — simple file-backed cache (`get`/`set`/`delete`/`gc`) used for things like API quota caching.
- `ImageHelper.php`, `Music.php` — image and audio/ID3 utilities (image editing/watermarking modules, `james-heinrich/getid3` usage).

### Database

- Uses `Medoo` (via `catfan/medoo`) as the query builder, MySQL backend, initialized in `Bot::initDatabase()`.
- All tables are prefixed with `dbPrefix` from `config.php` (Medoo's `prefix` option) — the DB is shared with other bots/services (database name `ingress_missions`), so the prefix is what namespaces this bot's tables (`bot_messages`, `bot_users`, `bot_message_edits`, etc.).
- `bot_messages` dedupes/logs every incoming message (keyed by bot name + chat id + message id) and is also used to look up original text when `edited_message` updates arrive; edits themselves are appended to `bot_message_edits` as a full history rather than overwriting.

### Configuration

- `config.php` (git-ignored) is a plain array returned from a PHP file: `botName`, `botApiToken`, `botHost`, API keys for ChatGPT/Gemini/Perplexity/Instagram-RapidAPI/Spotify-RapidAPI, DB credentials (`dbUser`, `dbPass`, `dbPort`, `dbPrefix`), and `logViewerPassword`.
- The bot talks to Telegram through a **local Bot API server** (`http://127.0.0.1:8081`), not `api.telegram.org` directly — relevant when debugging send/receive issues.

### Log viewer (`log-viewer/`)

- Small standalone admin web UI (`index.php` + `js/`) backed by `api.php`, session-authenticated with a single shared password (`config.php`'s `logViewerPassword`). Reads/parses files from `logs/`.

### Logs and scratch data

- `logs/` — rotating per-month log files (`log_YYYY-MM.txt`, `instaLog_YYYY-MM.txt`, `geminiLog_YYYY-MM.txt`), read by the log viewer.
- `scratch/` — developer scratch space for manual test scripts and one-off migration/debug scripts; not part of the application runtime.
