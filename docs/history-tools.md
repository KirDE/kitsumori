
## Similar participant profiles

`search_participants(query, cursor, limit)` complements exact profile resolution.
It reads at most 10,000 pre-question message metadata rows in the fixed bot/chat
scope, then hydrates only those authors' current profiles in batches of 100.
Matching includes literal fields, mixed Cyrillic/Latin and digit spelling
hypotheses, fragments and bounded edit distance. A short shared name prefix is
explicitly weak evidence, never a confirmed diminutive. Scores rank spelling,
not identity confidence. Profiles from another bot/chat or authors seen only
after the question cannot be returned.

Each candidate retains its stable ID, original profile fields, match basis and
one source message ID proving scoped activity. The source proves past activity,
not current membership or a real name. Results describe the current page, not
an exhaustive member roster. Continue `next_cursor` for older authors;
`candidates_truncated` means the returned top-k is not all page matches. Even a
single exact profile must not suppress plausible separate candidates. No
historical alias or real-name mapping is persisted automatically.
