# Daily AI usage

The shared usage ledger records one row per admitted provider attempt. Each bot
has its own allowance, even when two bots serve the same Telegram chat. By
default the ledger only reports usage. It does not change chat access,
cooldowns, the permissions for `/q`, or non-AI commands.

## Optional limits

Set `aiUsage` in the external platform settings. Shared defaults apply separately
to each bot. A bot can supply its own policy. For example, a synthetic bot could
allow 500 requests and 100,000 tokens per day, with a tighter cap in one chat.

```json
{
  "aiUsage": {
    "bot": {"requests": 500, "tokens": 100000},
    "chats": {"-12345": {"requests": 20, "tokens": 8000}},
    "moderation": {"bot": {"requests": 100, "tokens": 25000}},
    "tokenReservation": 250,
    "warnPercent": 80
  }
}
```

- Anti-spam profile and semantic checks use a separate budget. The main bot
  and chat caps cover ordinary requests, including background memory jobs.
  The optional `moderation` object accepts its own `bot`, `chats`,
  `tokenReservation` and `warnPercent` with independent defaults. Omitting it
  keeps anti-spam in reporting mode even if the main budget is exhausted.
  Both pools appear in the report. Plan for the sum of their allowances.
- Omit a scope or cap for no limit at that level. Caps are nonnegative integers.
  An explicit zero blocks calls in that scope. Chat keys are signed Telegram
  chat IDs. A chat cap applies only in that chat. Successful calls count against
  any bot cap as well.
- Each admission reserves one request and `tokenReservation` tokens, a positive
  integer that defaults to 1. Both scopes must have room. A denial adds no row
  and consumes no capacity. Its reason identifies the exhausted cap as
  `bot_requests`, `bot_tokens`, `chat_requests` or `chat_tokens`.
- An accepted reservation at or above `warnPercent` of any applicable cap
  returns a warning. The default is 80 and the valid range is 1 through 100.
  The provider call can still proceed.
- All counters reset at **00:00 UTC**. The admission time determines the day
  even if a reply or corrected usage arrives after midnight. Past rows remain
  available for reports.

Token limits check the reservation **before** a call. A completed response can
exceed it. For example, an account with 300 tokens left can reserve 250 and
receive a 350-token result. The ledger records all 350 and refuses further
calls against that cap for the rest of the UTC day. Other admitted calls can
still finish. Set a larger reservation to reduce this risk. The report shows
available usage counts, without estimating costs or provider billing.

## Attempts and retries

`AiUsageLedger::reserve` serializes admission and settlement per bot using a
short database transaction. Use a connection outside any other transaction.
The lock is released before calling the provider. A pending attempt occupies
its slot until settlement or the end of its UTC day, including after a worker
crash. The same opaque attempt ID cannot be admitted twice for one bot.
Duplicates return `duplicate`, including after a day boundary.

`settle` records the first outcome. A failed call releases both reservations.
Use a fresh attempt ID for a new provider call after failure. A repeated
settlement for the same outcome can fill previously unknown counters. It cannot
replace a measured value, including zero, or change the outcome.

The provider total takes priority. If both input and output are known, their
sum supplies a missing total. With incomplete usage the quota holds at least
the original reservation or the known partial count, whichever is larger.
The ledger stores a digest of the attempt ID, timestamps, scope identifiers,
state and counters. It stores no prompts, answers, usernames or media.

## Reading reports

Run `php cli_ai_usage.php` with the installation's usual
`BOT_PLATFORM_CONFIG_FILE`. The command reads the shared database and writes a
single JSON object to stdout. By default it returns today's UTC activity across
all registered bots. Set `BOT_ID` to the registry ID of one bot to restrict the
report. An unknown or empty ID fails the command. The chat filter applies
within each selected bot, so the same chat ID can produce separate rows.

The following examples use a synthetic bot and chat. The first selects one UTC
day and the second covers all of March.

```sh
php cli_ai_usage.php --from=2026-03-05
BOT_ID=sample php cli_ai_usage.php --chat-id=-12345 --from=2026-03-01 --until=2026-04-01
```

`--from` is inclusive and `--until` is exclusive. With only `--until`, the
report covers the preceding day. The JSON object includes `timezone`, `from`,
`until`, the `bot_id` and `chat_id` filters (null for all), and `rows`. Each
row identifies the registry `bot_id` and the canonical storage `bot_name`. An
empty `rows` array means no recorded attempts matched. Invalid arguments exit
with status 2. A registry or database error exits with status 1.

`report($from, $to, $chatId)` selects Unix timestamps from `$from` inclusive
to `$to` exclusive. Omitting the chat ID returns every chat of the selected
bot. Rows group by `period` (UTC date), `bot_name`, `chat_id`, `feature` and
`model`.

| Field | Meaning |
| --- | --- |
| `attempts` | All admitted attempts, including pending and failed calls |
| `requests` | Successful requests |
| `failures` | Failed requests |
| `pending` | Attempts awaiting an outcome |
| `missing_usage` | Successful requests without a reported or derivable total |
| `input_tokens`, `output_tokens`, `total_tokens` | Sums of known counts, excluding reservation estimates. A null sum means no measurements for that field. Zero means measured zero. |
