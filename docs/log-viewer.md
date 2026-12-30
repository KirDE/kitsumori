# Log viewer

Sign in with the shared viewer password. Pick a source, a bot and a month.
**All bots** merges the files for that source and month, newest first. Records
with the same timestamp keep filename and byte order across pages. Each row
shows the bot that wrote it. **Unattributed** marks platform and legacy records
with no reliable identity. These appear only in **All bots**.

The selector lists configured storage names and adds archived names found while
reading the month. Switching bots keeps the level and search filters and opens
the first page. Refresh keeps the selected bot, source and month. A browser
reload restores those choices when local storage is available.

Use the selector to answer “What did this bot do?” and search to find words in
the resulting entries. Searching for a name also matches mentions in messages.
The selector compares the exact storage name, including case. If the public
username changes, the history stays with the existing storage name.

## Shared archives

The selector is a filter within an authenticated viewer. Anyone authorized to
use the viewer can select **All bots**. The API takes the same `bot` parameter
on `get_entries`, `entry` and `download`. An empty value selects **All bots**.
The server checks ownership when indexing and again before returning content,
including individual chunks. A mismatched or stale entry ID returns HTTP 404.
ChatGPT previews pair records only within the same file, owner and trace.

The engine continues to append to common monthly files. New text records put
`[bot <URL-encoded storage name>]` after the timestamp and semicolon. Within
these records only, a continuation line that starts with a timestamp and
semicolon is prefixed with `!`. Already quoted lines get one more `!`. The viewer
reverses this when reading content. This keeps timestamp-like user text inside
its original entry.

The original core `bot_name` field stays available for media backfill. Instagram
metadata attempts and Spotify lookups retain their existing JSON envelopes
with top-level `bot_name`. The viewer also reads those fields in historical
records. Provider responses, user text, filenames and mentions cannot assign a
bot to an otherwise untagged record. No archive rewrite or migration is needed.
Existing [provider log redaction](downloader-api.md) also applies to downloads.
