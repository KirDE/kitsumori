# Reaction statistics

The shared `message_reaction` handler records individual reactions for every
bot. Telegram requires the bot to be a chat administrator and the update type
to be explicitly subscribed. If an operator overrides `allowedUpdates`, include
`message_reaction` for these reports. Anonymous `message_reaction_count`
totals never create individual actors, statistics or rewards.

The source message must already be in this bot's archive. An active reaction
belongs to one storage identity, chat, message, actor type, actor ID and emoji.
Custom emoji IDs remain strings. Migration 030 uses binary comparison for the
active key to distinguish emoji that have equal Unicode sorting weights.
It preserves existing rows, timestamps and recorded awards.

The handler locks the archived message and applies removals before additions
in a single transaction. It retains the historical event keys to recognize
retries. Reports count active reactions by creation time. Reactions from a
chat contribute to the recipient's count without attributing them to a user.
Self-reactions count in reports.

Wallet participates only where the effective module selection enables it.
It uses the original reward calculation and reverses the amount stored on
the active row. Self-reactions earn nothing. While Wallet is disabled, changes
affect only the reaction tables, including withdrawals of previously paid
reactions. No retrospective payments or debits are made when Wallet returns.
