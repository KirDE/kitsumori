# Bounded archive search

`search_messages` scans indexed message-ID windows before matching decoded text.
A global LOWER/LIKE predicate can exhaust MariaDB's four-second statement budget
on the large archive even with a small result LIMIT. Each call now reads at most
1,001 incoming rows and 1,001 saved assistant replies, merges by message ID,
and checks at most 1,000 rows in chronological order. Bot/chat/question cutoff,
date filters and cursor are applied before the window limit.

Default search includes saved assistant replies, labelled `source_role=assistant`;
they are never attributed to the requester recorded in the dialog row. Author or
participant filters search incoming messages only. Other context/media tools and
`count_mentions` retain their incoming-only scope (context also resolves bot IDs).

An empty page with `has_more=true` is not absence: continue with `next_cursor`.
Budget exhaustion means incomplete verification, not an archive error. Counts
remain bounded and report only lower bounds when their raw scan cap is exceeded.
Only saved history is available; this is not a full Telegram account search.

## Exhaustive requests and readiness

Explicit requests for all messages/replies/mentions enable a request-local final
answer gate. Each raw search started at a boundary tracks its exact filters,
direction and contiguous cursor. Unvisited pages require `continue_search`, which
uses server-held arguments and cannot broaden scope. Each continuation batches at
most eight existing 1,000-row pages / twenty returned messages, checking a
two-second continuation budget between pages; per-statement deadlines remain. Jumping cursors or changing
direction does not close an earlier unfinished traversal. The existing request
budget remains in force; exhaustion is reported as incomplete verification, never
as unfinished archive ingestion. Ordinary sampled requests do not force a full scan.

Exhausting queried streams establishes only lexical/filter coverage, not that all
implicit thematic references were discovered. Episode `coverage.complete=false`
and `selection_complete=false` describe ranked selection; separate
`archive_processing.historical_complete` refers to the captured backfill ceiling,
not live freshness or unknown Telegram gaps. Aggregate request logs now record
`stop_reason` and `search_progress` independently of ingestion.

## Membership evidence

`get_membership_history` searches typed join/leave service records by event subject,
not by the message sender (who may be an inviter/remover). `participant_overview`
includes this independent chronology; source/context results expose `type` and a
structured `event` plus a readable service-event summary. Joined/left subjects
retain stable IDs and historical display names. User-authored JSON and unknown,
empty legacy rows are never interpreted as membership evidence.

A saved join confirms an entry at that source date; it does not prove first-ever
membership when previous gaps or rejoins are possible. Missing legacy metadata
may only be restored from independently matching original Telegram event evidence,
not guessed from an empty first row. Never replay webhook, welcomes or moderation
when repairing archived metadata.

## Membership counts and transliterated handles

Use `count_membership_events` for numeric entry/leave questions. It scans compact
indexed metadata pages, hydrates only recognized service records, filters stable
event-subject IDs (not inviters), and deduplicates source IDs. Exact totals require
a completed backend scan with readable service payloads. Scan/time limits or
unreadable service records yield explicit lower bounds, never an exact count.
`legacy_rows_without_type` and unknown Telegram gaps are separate evidence limits;
complete scanning of confirmed typed records does not assert lifetime completeness.

Shared question configuration activates membership investigation for `/q`, `/c`
and aliases. After unique complete identity resolution, a premature final cannot
bypass the event counter; ordinary questions still do no eager archive work.

If a Cyrillic nickname does not match current profile text, resolve deterministic
Latin-username spelling hypotheses against bounded current-profile candidates,
then verify their current-chat, pre-question authorship through indexed metadata
windows. Never use a global DISTINCT/unindexed-author join before LIMIT. Keep
multiple matching stable IDs separate; transliteration is not proof of historical
aliases. Identity and count queries must pass real MariaDB execution, not just
SQLite fixtures or a plausible generated answer.
