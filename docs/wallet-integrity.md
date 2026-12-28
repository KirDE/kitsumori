# Wallet integrity

The ledger and wallet are updated together. Message rewards, reaction credits
and reversals change the balance by a signed amount under the wallet row lock.
Existing reservations survive these changes. Migration 027 checks for unique
keys on wallet owners and ledger events before adding missing keys. If there
are conflicting rows, the migration stops and preserves them for inspection.

Run `php cli_apply_decay.php --check` with the deployment's external configuration
and `BOT_ID` set to the selected instance. The audit compares each wallet with
the sum of its ledger entries in one read-only query. It reports the number of
inconsistent wallets, including missing wallets, for that storage identity.
Exit status 0 means the totals match, 1 indicates discrepancies and 2 means
the invocation is unsupported.

Historical decay recalculation has been retired. The old script path remains
so deployments overwrite the unsafe version. Running it with no arguments
exits before opening a database connection. The audit never rewrites historical
rewards or rebuilds balances. A matching total cannot verify the original reward
amounts if both the wallet and the ledger were previously changed.
