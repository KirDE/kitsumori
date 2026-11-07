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
