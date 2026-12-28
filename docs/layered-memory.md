# Source-backed social memory and deep archive research

## Architecture

The existing SQL archive remains authoritative. Additive migration 024 adds scoped
fact/episode records, independent live/backfill cursors, forgetting tombstones and
vector delivery/deletion outboxes. All tables belong to the original common
namespace and include `bot_name` and `chat_id`. No external identity is in source.

Qdrant is a rebuildable semantic index, not a second authority. A point contains a
256-dimensional embedding, stable record key and scope/participant/time/kind
metadata, not the original message or summary. Every search uses mandatory bot,
chat and question-cutoff filters. SQL rechecks all returned records and source
fingerprints. Missing/deleted/edited sources cannot substantiate an answer.
Text matching remains available, explicitly labelled if semantic search fails.

Migration 028 records the archive insertion position in `row_cursor`. Backfill
uses the snapshot at initialization. Live processing drains any pending messages
above the old Telegram cursor at migration time, then consumes newly inserted
rows in database ID order. A delayed lower Telegram ID can supply evidence once.
Only entries citing at least one fresh source are saved. The Telegram high-water
mark still determines reply context and historical coverage.

Migration 026 indexes the append-only edit history. Archive reads, summaries,
reply context and extraction use the newest edit for the same bot, chat and
message, ordered by Telegram edit time and then row ID. An empty edit clears
the old body. Each saved edit changes the source fingerprint. The next retrieval
excludes outdated facts and the vector audit queues their removal. The original
message remains available for combo accounting. A past edit does not by itself
start a new extraction or rewrite earlier replies.

`MemoryExtractor` separates self-reported facts from reported/joking/planned or
uncertain episodes. The inexpensive background default is `gpt-6-luna`, independent
of the chat's foreground model; there is no expensive-model fallback. Embeddings
use `text-embedding-3-small`. Both are operator-configurable. Weekly/monthly maps
are derived from verified records on read, rather than storing stale duplicated
biographies. Original quotations always outrank generated records. An older fact
must not override a newer explicit correction.

## One external configuration and scheduler

Add these fields to the existing external configuration, retaining every other
setting. This example contains no production identity:

```php
'shared' => [
    // Existing fields remain unchanged.
    'memory' => [
        'enabled' => true,
        'model' => 'gpt-6-luna',
        'embedding_model' => 'text-embedding-3-small',
        'qdrant_url' => 'http://127.0.0.1:6333',
        'collection' => 'community_memory_v1',
        // 'qdrant_api_key' => private operator secret, if required,
        'excluded_chats' => [],
    ],
    'jobs' => [
        // Existing jobs remain unchanged.
        'memory' => ['script'=>'cli_memory_dispatch.php', 'args'=>[],
                     'schedule'=>'* * * * *', 'timezone'=>'UTC'],
    ],
],
```

Provision Qdrant privately (loopback binding or authenticated private service,
persistent storage, pinned image version and restart policy), then call
`MemoryVectorIndex::provision()` once. A service outage must not be interpreted
as an empty archive. Changing the embedding model requires a new collection,
re-embedding and index rebuilding; do not mix incompatible embedding spaces.

The common scheduler dispatches `cli_memory_dispatch.php` with its existing trusted
bot identity. Extraction runs outside the shared feed/moderation queue. A per-bot
file lock prevents overlaps. The worker rotates through chats, honours disabled
AI/chat features, activation and explicit excluded chats. Live messages and old
history use separate transactional checkpoints. Each batch has bounded overlapping
context; a provider/embedding failure does not advance it. Repeated indexing is
idempotent. Qdrant failures leave committed vectors pending for the next run.

Monitor worker exit/results, `bot_memory_cursors` (including token usage,
`parse_failures` and `skipped_messages`), unindexed records and deletion outbox size.
Backfill is complete when each historical cursor reaches its saved ceiling with
no skipped messages. A finished backfill with gaps reports `historical_with_gaps`.
New messages continue independently. Coverage of saved messages does not establish
coverage of Telegram messages the bot never received.

### Recovering from malformed extraction output

Migration 026 also records failures per bot, chat and lane at the current cursor.
When the provider returns malformed extraction JSON or exhausts its output limit,
the next dispatch retries up to 25 new messages, then 5, then one message twice.
Retries omit overlap and reply parents. A successful batch resets the counter.
If the fifth extraction still fails, the worker records the isolated message
ID, lane, attempts and time in `bot_memory_skipped` in the same transaction that
advances the cursor. Skipped messages remain in the SQL archive and stay out
of extraction context. The worker logs the gap without storing failed prompts
or outputs. Transport errors, failed provider requests and embedding failures
leave both the cursor and retry count unchanged.

## Retrieval and user controls

`/q` and `/c` expose chronology overview, temporally diversified participant
samples, batch context reading, hybrid episodic search and weekly/monthly evidence
maps. Author-only or participant-only listing accepts an empty query. Broad
research uses a distinct budget (up to 14 tool rounds, 32 calls and 120 KB of
results), while ordinary requests retain their small budget and no eager archive
lookup. The model can select `begin_research`; broad requests also preselect it.
A broad response must verify independent events, cover different periods and state
coverage limitations. Long research answers are delivered visibly in multiple
messages instead of collapsing or hiding later pages.

`/q memory` includes the legacy explicit memory plus a labelled selection of
source-backed records with IDs. `/q forget ID` deletes an owned record and suppresses
its sources from re-extraction; `/q forget` clears the user's accumulated memory
through that message, removes related derived records and queues physical Qdrant
deletion. A full structured model delete follows the same path. Future statements
can be learned normally. Forgetting memory does not delete original Telegram/archive
messages. Period maps are rebuilt from remaining valid sources. Explicit legacy
memory stays compatible; it is not overwritten by background extraction.

## Verification

CI runs existing scenarios plus `test_layered_memory.php` and a real isolated
Qdrant service exercised by `test_memory_qdrant.php`. Verify transactional retries,
source and participant attribution, old/new-period coverage, scope/cutoff,
provider failure, forgetting and physical vector deletion. Real production-model
replays must never publish synthetic Telegram messages or rerun a webhook.
Evaluate the actual historical prompts, old promises, first mentions, the bot's own
recommendations, paraphrase-only search and ordinary zero-archive-call requests.
Record returned source IDs/periods, tool trace, latency and actual provider usage;
a longer answer or additional calls alone do not establish better quality.


## Archive throughput

The shared operator-owned `memory` settings accept `workers` (1–8, default 1)
and `run_seconds` (1–300, default 50). Each common dispatch starts deterministic
chat shards. A shard processes live messages first and archive batches second,
then immediately revisits remaining chats until its run budget expires. The
100-row/36K-character batch limits, extraction model and cursor transaction stay
unchanged. No new scheduler or per-instance configuration is needed.

Shard locks prevent overlapping invocations. Chat locks prevent duplicate batches
while an operator changes the worker count. A shared compatibility lock excludes
older exclusive-lock workers during a rolling deployment. A batch already in
flight may finish after the run budget; future dispatches cannot overlap it.
On a chat error, the shard reports the failure and continues with other chats
within its budget. It defers that chat until the next dispatch and exits with a
nonzero status after the pass.
The API request timeout and extraction/output bounds still apply. Empty shards or
an entirely idle pass exit without polling. Start with a small worker count and
measure successful cursor advances, API errors, SQL/Qdrant consistency and webhook
health before increasing it. More workers improve independent-chat throughput;
one chat is deliberately serialized and can now consume consecutive batches.
