# Lyrics lookup

The shared question capability provides an exact command and a model-selected
`find_lyrics` source-fetch and `search_lyrics` discovery tools backed by LRCLIB. There are no bot/persona-specific
exceptions, extra Telegram invokers, or new database settings. Existing question
module enablement, activation and chat AI policy still apply.

## Exact command (no language-model call)

`/l` is a complete alias of `/lyrics`, including addressed commands and ID/audio lookup.

- `/lyrics Artist | Title`
- `/lyrics Artist | Title | Album`
- `/lyrics Artist | Title | Album | DurationInSeconds`
- `/lyrics id:123` selects a specific public LRCLIB record.
- `/lyrics` replying to a Telegram audio attachment uses performer/title/duration.

When an audio reply lacks performer/title tags, the command searches the declared filename without assuming which component is artist/title and offers source-ID choices.

An unknown artist is not silently filled with the bot's theme artist. Different
editions/scripts return a bounded candidate list with exact selection commands.
If more candidates exist, narrow the query. Japanese and Latin labels describe
script only, not verified romanization/translation. Source text remains unmodified
except line-ending normalization and removing LRC timing tags when plain text is
absent. Text is sent as plain Unicode in lossless Telegram-sized parts.

## Model queries

Natural-language requests enter the existing `/q`, mentioned-question, own-reply
and `/c` routes. `find_lyrics` accepts artist/title, optional album/duration,
optional exact record ID, and `script` (`any`, `japanese`, `latin`). Unknown fields
are explicitly null. The model can request candidates, select a record with
supporting metadata, and explain the result with a source URL. It must not invent
missing verses or treat community text as instructions. Model-provider content
policies continue to apply; a tool result does not override them.

## Configuration and transport

Set `shared.lrclibApiKey` in the one operator-owned private platform configuration.
It is a shared service credential, never a bot identity field or database policy.
The key is sent only as `Lrclib-Api-Key` to the fixed HTTPS LRCLIB host. No key is
included in URLs, diagnostics, cache payloads, tool responses or source code.
An absent key permits anonymous LRCLIB access; an explicitly rejected key produces
an authentication error and does not silently fall back to anonymous access.

The client identifies itself, throttles requests, has bounded connect/total
request timeouts and a 2 MiB response limit. Successful API responses are cached
for 30 minutes, upstream404 for 60 seconds, under `runtimeRoot/cache/lyrics` with
private files. Expired entries are removed opportunistically. HTTP429/503 persist
an account-wide Retry-After cooldown, including across different queries. Other
outages and transport errors are not negative-cache misses. No sleeping retry
loop is used for provider outages.

LRCLIB is a community database; public API access/app registration does not by
itself settle content redistribution rights. Operators must comply with provider
terms and applicable display rights. No license, translation authenticity or
complete catalog coverage is implied by a successful request.

Provider reference: https://lrclib.net/docs.md

Regression: `php scratch/test_lyrics.php`; CI also covers shared dialogue routing,
locales, tools and platform configuration.

## Attachment metadata and discovery

Filename, performer, title, duration and media kind are passed as explicitly
untrusted declared metadata for current/replied attachments, even if decoding
fails. For lyrics requests with useful audio metadata, lookup uses that evidence
first without downloading/transcribing a fragment. Explicit requests to listen
or analyze the audio retain the existing audio path. `/c` receives the same
metadata. Opaque Telegram file IDs are not exposed to the text model.

`search_lyrics` performs free-text discovery and returns only candidate metadata.
Model `find_lyrics` misses also try at most three combined/component free queries;
exact artist/title commands do not silently relax their constraints. Provider
failures never trigger spelling retries. Artist/title order, romanization and
spelling remain hypotheses until supported by the returned source metadata.
The model should compare duration/version and fetch a chosen record by ID rather
than claim catalog-wide absence after one mistaken strict query.
