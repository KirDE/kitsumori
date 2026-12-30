# Processing a Telegram update

The webhook selects a bot using the verified secret, resolves the runtime
configuration and enters the platform gate before it reads the request body.
The bot constructor binds that configuration, an optional Medoo connection
and an optional Telegram API client. Construction consumes no update and
performs no database or network work.

```php
$bot = new Bot($config, $db, $telegram);
$bot->processUpdate(new IncomingMessage($bot->telegramUsername(), $requestBody));
```

Each call clears the previous update's permissions, modules, reply target and
edit state. Bot identity remains fixed. For scheduled delivery use a separate
context with an explicit destination. No inbound message is needed.

```php
$sender = new Bot($config, $db, $telegram);
$sender->sendOutbound($destination, $text);
```

## Early exits

1. Unsupported [update types](telegram-updates.md) stop before logging the
   payload. For supported events, redact activation codes in the log and
   archive copy. The command handler still receives the original input.
2. Admission moderation runs first. Membership-only events end there.
   Reactions take a separate route. Callbacks use the button actor and
   register the interaction without creating a message archive row.
3. New messages run join cleanup and learned moderation before the archive
   check. These stages use their own delivery ledgers. A blocked message stops
   before registration, rewards and replies. A failed moderation check requests
   webhook redelivery.
4. Private group admin commands use the ephemeral delivery claim and dispatch
   directly. Invalid and repeated commands stop there too. No shared history,
   passive reply or pending download is triggered.
5. Ordinary messages are archived once per storage bot name, chat and message
   ID. Edits compare against the latest content before moderation. Record real
   edits separately so streaks still use the original text. An edited Telegram
   command stops after the history write.

## Prepared interactions

Register the sender before loading permissions and modules. Release the webhook
when the runtime allows it. Process pending deletions for messages and edits.
Callbacks go directly to their owner.

For regular messages, bot senders and foreign commands stop before module hooks.
Streak checks skip edits. Module preprocessing runs before text reactions,
including the enabled welcome hook for service messages. Text reactions precede
command dispatch. A leading slash excludes alias handling. Commands keep their
module's access and activation checks. A handled alias suppresses the passive
question handler while other passive listeners remain eligible.

A reply to bot output may enter the dialogue handler. A skipped reply sends
nothing and changes neither dialogue nor user memory. Only the new-message
path subsequently processes queued downloads.

Run `php tests/test_message_pipeline.php` for an offline characterization
with two bot identities, a shared SQLite archive and synthetic Telegram and AI
responses.
