# Telegram update routing

An incoming request identifies the bot through its unique webhook secret.
`IncomingMessage::envelope()` preserves the original update type, payload and
optional chat, sender and update IDs. An edit also exposes the existing normalized
message view for command detection and history. A callback takes its sender from
the button interaction. A reaction sent on behalf of a chat has no user ID.
Unknown or ambiguous updates stop before message processing. Diagnostics record
only a bounded type name or a malformed marker.

The core handlers accept messages, edits, both membership events and callbacks.
Membership moderation runs independently of the installed chat modules. Modules
declare additional event names in the trusted registry. The scheduler,
`register.php` and the deployment health check use `WebhookSubscription::plan`.
Without an override it unions the core handlers and the effective handlers for
all allowed chat themes or all runtime policy scopes, including chat zero.
A single chat can therefore require a subscription for the entire bot. Event
processing still uses that chat's policy.

An explicit `allowedUpdates` list remains authoritative. Omit the option for
automatic handler discovery. A configured empty list selects the
[Telegram default](https://core.telegram.org/bots/api#webhookinfo), which
excludes membership changes for other users and individual and aggregate
reaction updates. The registration CLI and scheduler report any excluded
handlers under `excluded_handlers`. Resolve a conflict by removing the
override or adding the required events. Reconciliation checks the remote
subscription against the selected set and preserves pending updates.
