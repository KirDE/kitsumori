# AI chat models

The operator defines chat models in `shared.aiModelCatalogue`. Each bot can
limit the available choices. A saved runtime policy selects a model for the
bot or a specific destination. The existing AI access, activation and module
checks still apply.

## Add a model

Set `BOT_PLATFORM_CONFIG_FILE` to the installation's existing bootstrap file.
Use the [platform settings CLI](platform-config.md#resolution-and-management)
to read the current registry revision.

```sh
php cli_platform_settings.php --status
```

This example assumes registry revision 4 and a bot with the synthetic registry
key `example`. It copies the built-in choices, retains the legacy alias and
adds a text-only model. Replace `example-text` with an ID supported by the
configured chat provider. The catalogue describes capabilities and cannot add
a new provider integration.

```sh
php cli_platform_settings.php --patch --revision=4 <<'JSON'
[
  {"path":["shared","aiModelCatalogue"],"value":{
    "default":"gpt-6.3-astra",
    "standard":"gpt-6-luna",
    "aliases":{"gpt-6.1-sol":"gpt-6.3-astra"},
    "models":{
      "gpt-6.3-astra":{"text":true,"web_search":true,"images":true,"image_analysis":true},
      "gpt-6-luna":{"text":true,"web_search":true,"images":true,"image_analysis":true},
      "example-text":{"text":true,"web_search":false,"images":false,"image_analysis":false}
    }
  }},
  {"path":["bots","example","allowedAiModels"],"value":["gpt-6.3-astra","gpt-6-luna","example-text"]}
]
JSON
```

Assigning the whole catalogue replaces any existing custom entries. For an
already managed catalogue, add just the new model at
`["shared","aiModelCatalogue","models","example-text"]` and update any
applicable allowlists in the same patch.

* Each model requires four Boolean flags. `text` makes it eligible for chat,
  `web_search` permits search, `images` permits generation and editing, and
  `image_analysis` permits visual analysis of attachments. A feature must
  also be allowed by the destination policy. Set `enabled` to `false` to
  retire an entry.
* Aliases map directly to canonical IDs. Without a custom catalogue the
  built-in compatibility rule maps `gpt-6.1-sol` to `gpt-6.3-astra`.
  Keep that rule while saved policies still use the old ID.
* `shared.allowedAiModels` can restrict all bots to a list of canonical IDs.
  A bot's `allowedAiModels` can narrow that list. Without either restriction
  all enabled text models are available. Configuring a catalogue or an
  allowlist pins chat requests to the configured provider and disables
  automatic retries through other providers.
* `default` and `standard` supply the primary and standard choices for initial
  and legacy policies. A bot can override them with `aiDefaultModel` and
  `aiStandardModel`. Keep both choices within the bot's allowed models.
  Existing database policies retain their saved IDs.

## Select a model

Use the bot's registry key as `BOT_ID`. List the permitted models and inspect
both the bot policy and the destination override. Chat ID `0` means the
bot-wide policy. A destination row contains only its own settings.

```sh
export BOT_ID=example
php cli_runtime_settings.php --models
php cli_runtime_settings.php --show --chat-id=0
php cli_runtime_settings.php --show --chat-id=-53
```

For a bot using [database runtime settings](runtime-settings.md), pass the
revision of the **target row** and the positive ID of the operator making
the change. If `--show` returns `null` for a new destination, use revision
`0`. The example creates an override for chat `-53` and reads it back.

```sh
php cli_runtime_settings.php --model=example-text --chat-id=-53 --revision=0 --actor=72
php cli_runtime_settings.php --show --chat-id=-53
```

`--model` saves the canonical ID, preserves other fields and records the
change in the runtime audit log. A revision conflict exits with code 2.
Read the row and catalogue again before retrying. Database-backed platform
edits and runtime policy writes lock the same platform revision. A concurrent
platform change also causes a conflict, even if the chat row is unchanged.
An unknown, retired, excluded or
non-text model cannot be selected.

## Retire a model

Add the replacement first. Move defaults, initial policies, bot-wide rows
and explicit chat overrides while both models are available. Check aliases
and allowlists for every affected bot. Then retire the old ID with a new
platform revision. This order keeps stored policies resolvable throughout
the change.
