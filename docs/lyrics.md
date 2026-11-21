# Lyrics lookup

The shared question capability provides an exact command and a model-selected
`find_lyrics` metadata lookup, `search_lyrics` discovery, `resolve_song_identity` web/canonical resolution and `select_lyrics_record` selection tools backed by LRCLIB. There are no bot/persona-specific
exceptions, extra Telegram invokers, or new database settings. Existing question
module enablement, activation and chat AI policy still apply.

## Exact command (no language-model call)

`/l` is a complete alias of `/lyrics`, including addressed commands and ID/audio lookup.

- `/lyrics Artist | Title`
- `/lyrics Artist | Title | Album`
- `/lyrics Artist | Title | Album | DurationInSeconds`
- `/lyrics_id_123` selects a specific public LRCLIB record as one Telegram command. The old `/lyrics id:123` syntax remains supported.
- `/lyrics` replying to a Telegram audio attachment uses performer/title/duration.

When an audio reply lacks performer/title tags, the command searches the declared filename without assuming which component is artist/title and offers source-ID choices.

An unknown artist is not silently filled with the bot's theme artist. Different
editions/scripts return a bounded candidate list with exact selection commands.
If more candidates exist, narrow the query. Japanese and Latin labels describe
script only, not verified romanization/translation. Source text remains unmodified
except line-ending normalization and removing LRC timing tags when plain text is
absent. Selected records are displayed as rich HTML cards: heading, artist, album and m:ss
metadata, literal source verses and a plain LRCLIB attribution without an API link.
All provider fields are escaped once; line/stanza boundaries remain intact.
Long records are packed into bounded, numbered rich parts. The shared sender
retains edit deduplication, first-part reply and plain-text fallback. Candidate choices are rendered by the application as separate rich blocks, with each
selection command on its own line as literal text, not code or a Markdown link.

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

## Model/application boundary

Every lyrics tool result is centrally reduced to an allowlisted metadata shape.
No `lyrics`, `plainLyrics`, `syncedLyrics`, attachment payload or unknown field
can reach the model through that boundary, including injected/test clients.
Candidate metadata contains `/lyrics_id_<ID>` as its selection command.

For an explicit request to use the lyrics-display function, the model can call
`select_lyrics_record` with an ID seen in this request's lookup results. This is
a request-local metadata selection, not a Telegram send. Link/metadata-only
questions and unknown IDs cannot enqueue display. The final application path
consumes the selection once, rechecks access, and invokes the existing lyrics
client/sender independently of model text. No refusal-text inspection, policy
override prompt, model-generated verse or persisted full-lyrics dialogue entry
is involved. Passive `[SKIP]` and disabled access still prevent delivery.

The operator's source/usage obligations remain unchanged. This change separates
metadata reasoning from the application's existing content-display function; it
does not change provider permissions or a model provider's policies.

If a display request ends with source candidates but no explicit model selection,
the application renders the verified metadata choices itself with plain compact
commands, rather than depending on model Markdown formatting. This is not an
automatic text publication; an explicit user command selects the record. Both
the selected-record and candidate-list presentations are consumed only once.

## Keyword identity recovery

A catalog miss or missing artist/title in a natural-language lyrics request is not
a catalog-wide absence. If hosted web search is allowed by the effective destination
policy, the request must attempt keyword/phonetic/transliteration identity research
before asking for an artist or stopping. Only provider `web_search_call` output
is accepted as evidence of that attempt. The isolated resolver strictly checks canonical names and aliases against the
catalog before returning record IDs; web pages never become lyrics sources.
An unavailable/failed web tool, service auth/rate/outage errors and explicit disabled
web-search policies remain distinct and do not create retry loops or bypass policy.
The isolated tool call uses a separately configurable identity model and the effective web policy, without
chat history or persona. It runs once per user request; the bounded main Responses
loop and metadata-only body boundary remain intact.

Bare requests such as `Bot, текст unravel` enter the same evidence and candidate
presentation path as explicit verbs. Composition and non-musical document requests
remain excluded. Exact `/lyrics` and `/l` commands keep their strict semantics.

Hard identity recovery uses medium reasoning in the isolated identity-service subrequest;
artist-anchored follow-up searches establish canonical aliases rather than repeatedly
querying an informal phrase. The conversation model, destination policy and stored configuration are unchanged.
The application formats only command IDs nominated by the model and observed in this
request's metadata results. Broad unrelated search hits are not auto-published as choices.
This reads metadata IDs only, never refusal wording or model prose as song content.

For an explicit display request, a sole last `find_lyrics(record_id=...)` success
also identifies the selected metadata record: the application need not wait for a
redundant selection call. This only applies to a positive text-bearing ID, never
broad discovery, multiple verified versions, a different nominated choice or
metadata-only requests. Source fetching, once-only delivery and access checks
remain in the existing independent application path. No refusal text is inspected.

Identity input strips only a configured leading bot alias or runtime username;
an address to the assistant must not become a speculative artist query.
Unconfigured artist prefixes and significant title punctuation remain untouched.

When web listings use an informal title that fails strict catalog matching, the
resolver supplies at most 60 exact-artist catalog metadata entries to a second,
different web-evidence alignment stage. It may choose observed IDs with source URLs, or propose web-evidenced canonical
titles outside the partial catalog sample. IDs are fetched/rechecked, and new titles
are strictly matched with the web-identified artist. A partial inventory is never
treated as the entire catalog. This is not a generation
retry or nearest-title guess: unverified IDs and other artists are rejected,
lyric fields never enter either identity request, and at most two isolated
identity stages run per user request.

`shared.lyricsIdentityModel` optionally selects the independent semantic-search
service model. Its default is the engine general model (`ChatGPT::CURRENT_MODEL`),
not the persona/chat tier. This keeps alias research reliable when the chat model
is a smaller model. The main answer model is not switched, existing API credentials
are reused, and destination web/activation/access restrictions still apply before
either search stage. No production configuration edit is required for the default.

Strictly resolved identities/versions are authoritative request metadata. Later
broad searches cannot replace them with unrelated records. If the model omits
choice commands, the application still presents those verified versions as rich
choices; explicit access/SKIP and consume-once checks remain in force.
