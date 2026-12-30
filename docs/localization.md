# Chat languages

The bundled catalogues provide Russian, English and Spanish. Without an explicit
policy, chats default to Russian and the picker lists `ru`, `en`, `es`, followed
by any additional languages with valid metadata. Existing translation overrides
without metadata keep working for bundled languages.

## Add a language

Use the [platform settings CLI](platform-config.md#resolution-and-management).
Read the current revision with `php cli_platform_settings.php --status`, then
send a JSON array on standard input to
`php cli_platform_settings.php --patch --revision=<revision>`. This example
assumes a synthetic bot with the registry key `example`.

```json
[
  {"path":["translations","de","_meta"],"value":{"name":"Deutsch","english":"German"}},
  {"path":["translations","de","settings","updated"],"value":"Gespeichert."},
  {"path":["translations","de","memory","saved"],"value":"Gespeichert.\n{memory}"},
  {"path":["bots","example","localization"],"value":{"enabled":["de","en"],"default":"de","fallbacks":["en","ru"]}}
]
```

Language codes use two or three lowercase ASCII letters. Telegram command menu
language codes require two letters. The picker displays `name` and AI response
instructions use `english`. Both names must start with a letter, have at most
64 characters and contain only letters, combining marks, spaces, periods,
parentheses, apostrophes or hyphens.

## Control availability

`shared.localization` applies to bots without their own policy. A bot's
`localization` replaces that whole object. Set the shared `enabled` list
explicitly to limit a new language to specific bots.

* `enabled` orders the selectable language codes. The first is the default
  unless `default` specifies another enabled code.
* `fallbacks` orders the languages to consult when the selected catalogue
  lacks a message. The default order is the bot default, then Russian, with
  duplicates removed. A fallback can be hidden from the picker.
* Both lists must be nonempty and contain unique, known codes. A saved
  language that becomes unavailable resolves to the current bot default.
  The original chat setting survives and takes effect again if re-enabled.

Use the domain and message ID from the bundled translations and retain each
ICU placeholder. The `memory` domain covers `/q memory`, `/q forget ID` and
`/q forget`. Preserve `{memory}` in `saved` and `{id}` in `entry` so users can
find the deletion ID. The bot escapes dynamic values for Telegram HTML.
Keep button labels and memory entry text plain.
