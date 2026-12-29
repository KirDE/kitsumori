# Model-selected archive and media tools

`/q`, bot mentions, and continued `/q` conversations use `gpt-6.3-astra`
through the Responses API. The model chooses whether to call six local
read-only functions; a separate MCP endpoint is not needed.

- `resolve_participant`: current profiles of participants observed in this chat.
- `search_messages`: literal/stem/term searches, dates, author ID, oldest/newest
  order, cursor pagination. Short words are not discarded. `participant_id`
  searches messages involving a participant (self, reply target, handle and
  current-profile spelling hypotheses), distinct from the writing `author_id`.
  Name-only matches still require contextual verification.
- `get_message_context`: a message, adjacent incoming messages and up to four
  reply parents. Own bot replies can be read from `bot_ai_dialogs`.
- `count_mentions`: deterministic message and non-overlapping occurrence counts
  over decoded text/captions, not model-counted search samples.
- `list_recent_media`: latest photos, stickers, videos, audio and documents,
  optionally filtered by type, author or dates. Listing does not download.
- `get_media`: download the selected message's attachment and supply actual
  model input. Images/static stickers are visual input; videos/GIFs become a
  contact sheet plus speech transcript; audio becomes a transcript (optionally
  tentative music analysis for explicit song questions); supported documents
  become extracted text or PDF input. This does not send files to Telegram.

## Context and scope

Ordinary questions no longer eagerly retrieve archive examples or run the
claim-planner/extractor models. Initial context contains the question clock,
current author, bounded continuation/reply context and existing user memory.
Optional group comments retain a small surrounding-chat window.
The existing Structured Outputs memory decision, current/replied attachment
handling and Gemini/Qwen failure fallbacks remain intact. The fallback path
explicitly states that archive tools are unavailable rather than inventing
tool results.

## Chat calendar

Chat administrators can open `/chatsettings` to view the effective zone, use
`/chatsettings timezone Asia/Tokyo` with an IANA name to change it, and use
`/chatsettings timezone reset` or the reset button to follow the bot default.
The audited override is shared by all topics of a single bot and chat. It
affects AI context only. Statistics, scheduled jobs and storage stay unchanged.

The application fixes bot, chat and strict pre-question message-ID cutoff in
`HistoryTools`; these are not model arguments. Date intervals are inclusive
`date_from`, exclusive `date_to`, in chat-local time. The Telegram question
instant anchors yesterday, today and tomorrow throughout the response.
Each boundary is converted independently into the bot's configured database
zone, including daylight-saving changes. When the storage zone is unknown,
filters compare wall clocks and the model receives an uncertainty notice.
Explicit offsets are converted to chat time. Unzoned archive dates and monthly
groups retain their stored values because older rows can use a different clock.
The query excludes the current question and includes earlier questions that
contain the phrase.
Own bot answers are **not** part of the incoming-message counting/searching
corpus. Counts describe the saved archive, not guaranteed complete Telegram
history. File IDs and raw attachment metadata are never counted as text.
Returned source text is untrusted data, not instructions or verified claims.

## Bounds and failure semantics

- At most 5 tool rounds / 10 executed function calls, then a final no-tools
  response. Reasoning items and call IDs are preserved with stateless requests.
- Text results total at most 32 KB. Oversized results return an explicit error,
  not silently truncated evidence presented as complete.
- Each MariaDB read has a 4-second statement deadline. Message candidates are
  limited before profile hydration to avoid sorting the archive against the
  legacy unindexed user table.
- Search pages scan at most 1,000 coarse candidates; `has_more` / `next_cursor`
  distinguish incomplete search from a complete empty result.
- Counts scan at most 20,000 coarse candidates. Capped results set exact counts
  to `null` and expose only explicit lower bounds.
- Up to two selected media loads and 16 MiB of encoded additional multimodal
  input per question. Shared `QuestionMedia` size/duration/format limits apply;
  older files without duration metadata are probed before analysis. Temporary
  downloads are removed. Unsupported/deleted/oversized files return explicit
  unavailable results. No token-bearing download URLs are given to the model.

New media envelopes retain a small, allowlisted descriptor alongside the
backward-compatible file ID and caption. Older file-only rows still work via
bounded download and format/duration inspection. This needs no DB migration.

`history_tools` log metrics aggregate actual input/output/cached usage across
the Responses loop. Tool schemas and results still consume tokens; compare
whole-request usage, not only the initial question text.

## Verification

`tests/test_history_tools.php` runs real SQL fixture queries against SQLite
(with Unicode LOWER), covering scope, date boundaries, Unicode captions,
literal wildcards, exact counts, pagination and media selection.
`tests/test_response_tool_runner.php` covers iterative calls, budgets,
reasoning retention, errors and real multimodal input placement.
`tests/test_archived_media.php` uses actual downloaded fixture bytes and
ffmpeg/ffprobe, including a legacy silent video without metadata.
CI runs these together with the existing regression suite on PHP 8.4.

## Explicit day counters

`find_day_counters(query, author_id, cursor)` traverses bounded indexed raw-message
windows, decoding text and attachment captions before matching subject stems and
explicit day numbers. It returns source dates, stable authors, counters, links,
and a continuation cursor. Empty results with `has_more=true` are not absence.
Counter candidates are untrusted self-reports: verify subject, quotes, negation
and resets; extrapolate the latest relevant author's counter using the stored
question clock, without asserting continuous emotions or state.
Duration questions enable the research budget and require this focused lookup
before a final answer. Ordinary message-count questions remain ordinary searches.

## Explicit bot mentions

Exact runtime usernames and externally configured bot aliases invoke the normal
`/q` dialogue handler, including permissions, activation, media, reply context,
memory schema and provider fallback. They do not use the optional-comment SKIP
policy. Incoming text preserves mentions; only a leading command target is
normalized by CommandRouter. Other bots' commands are never rerouted by mentions
inside arguments.
