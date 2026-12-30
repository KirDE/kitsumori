# Wallet and order presentation

Set these optional fields on an existing profile in the shared platform settings.
The bot uses the profile and language selected for the destination chat. A profile
without economy settings uses the localized `wallet.currency` label and standard
Unicode emoji.

```json
{
  "economy": {
    "currency": {
      "en": "points",
      "es": "puntos",
      "ru": "баллы",
      "default": "points"
    },
    "emoji": {}
  },
  "prompts": {
    "treat": "Use a short celebratory sentence.",
    "penalty": "Use calm, polite wording."
  }
}
```

`economy.currency` also accepts a single string for all languages. Use plain
text, including literal punctuation such as `&`. The formatter escapes the
label for Telegram HTML. A locale missing from the map uses `default`, then
the translated label. Keep the label short enough for receipts and command
descriptions.

Each entry in `economy.emoji` maps a role to a Telegram custom emoji ID.
Use decimal strings to preserve large IDs. Available roles are `wallet`, `coin`,
`growth`, `earn`, `spend`, `reward`, `penalty`, `edit`, `top` and `debt`.
Leave the map empty on accounts that cannot send custom emoji. Each custom
emoji includes a Unicode fallback. If Telegram explicitly rejects custom emoji
in a text receipt, the bot retries the text once with Unicode and the same
reply routing. It never repeats the order or debit for that retry.

For custom wording, map keys in the profile's `translations` to entries in
the shared translation catalogues. Preserve the ICU placeholders in the
bundled templates, including `{currency}` and any `{emoji}`. Existing overrides
that name a currency literally should use `{currency}` to follow the selected
profile. The wallet, treat, help, image, chat and statistics templates all
use the same label. The optional `prompts.treat` and `prompts.penalty` style
instructions supplement the localized generation tasks. Keep the literal
`false` response for harmless text in any override of `chat.penalty_prompt`.

These settings affect display only. Wallet storage, transaction identities,
prices and reward calculations remain in milli-units, with 1,000 per unit.
