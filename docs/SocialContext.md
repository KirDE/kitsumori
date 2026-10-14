# Bounded social context retrieval

## Dated day counters

For a current question such as «сколько дней @handle ...», a separate bounded
author-scoped search retrieves the latest explicit «день N» source messages
before the question, including media captions. These candidates precede general
topic evidence so older high-ranked replies cannot hide the newest counter.
They remain self-reports: the model checks the subject, negation, quotations and
plans, and qualifies any continuation as the author's counter.

The prompt carries the current question's stored timestamp on the same clock as
historical messages, with an explicit timezone-labelled Telegram timestamp
fallback. Historical source and reply-parent timestamps are retained. Day-count
answers use the latest relevant counter plus calendar-day difference, not the
number of retrieved messages. Regression: `scratch/test_q_duration_counters.php`.

Koba answers `/q` and optional Koba mentions with a bounded evidence bundle
instead of sending the complete group history to the model.

## Retrieval flow

1. Restore up to four messages from the direct reply chain using stored
   `reply_to_message_id` values and label every author.
2. Extract up to four uncommon terms from the current message and direct reply.
3. Search the current chat's complete stored history through MariaDB FULLTEXT.
   Conservative Russian ending removal allows, for example, `акула` to match
   `акулу` and `акулой`.
4. Load up to four previous direct exchanges between the current author and the
   replied-to author.
5. Load up to four recent reply examples from the replied-to author as style
   evidence.
6. Deduplicate messages already present in the reply/dialog context and cap the
   historical evidence block at 4,500 characters.

The prompt labels all retrieved material as untrusted context. It tells the
model to preserve uncertainty and not turn one joke or claim into a durable
fact. Retrieval failure is logged and does not break the normal response.

## Storage and deployment

Migration `012_social_context_search.sql` adds one FULLTEXT index to the
existing `bot_messages.message` column. MariaDB builds the index over existing
rows, so a separate data backfill is unnecessary. `cli_social_context_smoke.php`
blocks deployment if the index is absent or has the wrong type.

## Deliberately deferred

- no MCP service;
- no vector database or embeddings;
- no automatically inferred permanent personality or relationship labels;
- no autonomous posting-frequency changes.

These can be evaluated after observing whether exact historical evidence and
pair-specific examples produce sufficient recall and sarcasm handling.
