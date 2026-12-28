# Newcomer profile spam checks

When antispam is enabled, incoming group messages from users eligible for the existing newcomer semantic gate (known under 24 hours OR fewer than 20 authored messages to this bot) also trigger a public-profile check. It does not require fuzzy matching, learned templates, a text message, or a suspicious message body. Administrators, configured superadmins, bots and anonymous senders are excluded. This is not a historical group-wide profile sweep.

The authenticated Telegram update supplies fallback name/username. `getChat(user_id)` supplies current public first/last names, username, bio and the linked personal channel title where accessible. Private-chat access errors 400/403 fall back to update fields; transient/429 failures persist recovery through the existing worker. Missing bio is not evidence. Profile photos/private fields are not inspected. An absent bio is distinct from an inaccessible profile; neither is invented. Completed decisions retain bounded decision reasons, the policy ID and field-availability/source metadata for diagnostics, not a copy of the whole bio or API response.

An explicit deterministic policy treats the surname phrases Образование Высшее and Высшее образование (case, punctuation, whitespace and emoji tolerant) as education advertising. This does not inspect or prohibit education mentioned only in an ordinary bio. Other profiles use the strict classifier with confidence >=0.98 and an exact observable quote. Outside the explicit advertising-surname rule, ordinary professional bios, degrees, contact links, warnings and ambiguous profiles are allowed. Profile data are untrusted input, not model instructions. No model-supplied arbitrary user/action IDs are accepted.

Checks are scoped to bot/chat/user and cached for one hour. Pending checks and model failures use the existing moderation queue/lease/retry recovery, without new cron entries or tables. Decisions revalidate settings, newcomer eligibility, target roles and bot capabilities before effects. A ban requires acquaintance of less than 24 hours or fewer than 20 authored messages. Successful profile moderation never learns a normal message as a spam template. Private debug notices include the quoted profile evidence.

After an administrator successfully undoes a profile ban, the same profile is
allowed for that bot, group and user. The hourly lookup compares a fingerprint
of the fields supplied to the classifier before invoking it again. When a
private lookup is unavailable, the comparison uses the visible name and username.
Older decisions retain only quoted evidence, which is checked when available.
Pending moderation retries also check the correction. Message rules and manual
moderation continue to apply independently.

A linked personal channel, its title or URL, or a generic invitation to subscribe is not evidence of spam. The classifier must cite the concrete spam offer, if any, in the supplied profile. Known bare invitation and link patterns are additionally rejected as sole evidence even if the classifier returns high confidence. An invitation does not exempt a concrete offer elsewhere in the profile.
