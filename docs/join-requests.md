# Group join requests

The `join_requests` module is off by default. Add the ID to the complete
module list for the desired group in its runtime policy. If the bot uses
profiles without database policies, enable the module in the selected profile.
The shared webhook reconciler includes `chat_join_request` while any eligible
scope needs it. If the operator has an explicit `allowedUpdates` list, include
that event there as well.

The bot needs the Telegram administrator right `can_invite_users`. A moderator
must own the group or have that same administrator right. A platform role
alone grants no access. Rights are checked on opening the inbox and again
on each refresh and decision.

## Reviewing requests

Run `/joinrequests` in the group. Telegram must support
[ephemeral messages](https://core.telegram.org/bots/api#ephemeral-messages).
The bot first sends a generic receiver-only message. Applicant links and
decision buttons are delivered exclusively through
[editEphemeralMessageText](https://core.telegram.org/bots/api#editephemeralmessagetext)
after Telegram confirms an ephemeral target. If this fails, use Telegram's
native request list. The bot never falls back to posting details in the group.

Each page shows up to five pending requests. Use the numbered Approve or
Decline button for one applicant. Only an explicit moderator action calls
[approveChatJoinRequest](https://core.telegram.org/bots/api#approvechatjoinrequest)
or [declineChatJoinRequest](https://core.telegram.org/bots/api#declinechatjoinrequest).
For [assigned requests](https://core.telegram.org/bots/api#chatjoinrequest)
the bot asks Telegram to queue the decision for human review. Greetings stay
on the actual member-join service message.

## Retention and conflicting decisions

The inbox shows only new applications received while the module is active.
Use Telegram for older entries. Each bot and chat has an independent current
request per applicant. The inbox keeps the applicant ID, a short display name,
event time, update ID, opaque button token and state. It discards biographies,
invite links and private chat IDs. A new application invalidates prior buttons.

The first decision claims the request before contacting Telegram. An explicit
rejection such as missing permissions leaves it available for a manual retry.
If delivery is uncertain, check Telegram before taking further action. The bot
does not retry the decision. A membership event or Telegram reporting a missing
request removes stale entries from view. Closed requests lose their display
name and remain briefly for deduplication.

The shared scheduler removes pending and closed rows seven days after the
request, even when the module has since been disabled. This local retention
window makes no approval or rejection in Telegram.
