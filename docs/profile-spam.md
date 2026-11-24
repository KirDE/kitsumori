# Newcomer profile spam checks

When antispam is enabled, incoming group messages from users eligible for the existing newcomer semantic gate (known under 24 hours OR fewer than 20 authored messages to this bot) also trigger a public-profile check. It does not require fuzzy matching, learned templates, a text message, or a suspicious message body. Administrators, configured superadmins, bots and anonymous senders are excluded. This is not a historical group-wide profile sweep.

The authenticated Telegram update supplies fallback name/username. `getChat(user_id)` supplies current public first/last names, username and bio where accessible. Private-chat access errors 400/403 fall back to update fields; transient/429 failures persist recovery through the existing worker. Missing bio is not evidence. Profile photos/private fields are not inspected.

A separate strict classifier accepts only explicit solicitation with confidence >=0.98 and an exact observable profile quote. Ordinary professional bios, degrees, contact links, warnings and ambiguous profiles are allowed. Profile data are untrusted input, not model instructions. No model-supplied arbitrary user/action IDs are accepted.

Checks are scoped to bot/chat/user and cached for one hour. Pending checks and model failures use the existing moderation queue/lease/retry recovery, without new cron entries or tables. Decisions revalidate settings, newcomer eligibility, target roles and bot capabilities before effects. Existing policy is retained: bans only when acquaintance is under 24 hours; otherwise delete-only for eligible low-activity users. Successful profile moderation never learns a normal message as a spam template. Existing private debug notices include the quoted profile evidence.
