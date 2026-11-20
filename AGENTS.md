# Universal engine repository

- This repository contains reusable engine code, not an inventory of live bots.
- Never hardcode concrete bot IDs, usernames, profile/persona names, administrator
  or destination chat IDs, endpoint paths, credential registry paths, or deployment
  identity lists in runtime code or CI.
- Keep real identities, tokens, personas, prompts, appearance and deployment settings
  in operator-owned external configuration. Discover profiles/instances dynamically.
- A new bot must be provisionable solely through external configuration and the
  existing common scheduler, without PHP/CI edits or a new engine deployment.
- Synthetic fixture identities and synthetic profile text are allowed in tests.
  Retain the 20-arbitrary-instance provisioning/isolation regression.
- Preserve runtime policies, all historical data and bot_name isolation, activation, webhook
  secret checks and background-worker identity across migrations. Do not test by
  publishing synthetic Telegram messages or replaying historical moderation.
- See docs/single-deployment-migration.md for the current deployment contract.

- All instances use ONE invoker URL, ONE external configuration file (including
  personas/prompts/translations), ONE common runtime and the original shared
  table family isolated by bot_name. No per-instance adapters, directories,
  configuration files, table prefixes, stores, provisioning or deploy steps.

- Shared capabilities (including dialogue routing and replies to bot output) must
  behave identically across all bots. Any intentional behavioral difference must
  come from explicit configuration, not a hardcoded bot identity or implicit
  persona/theme exception. Private-chat defaults must not gate group reply routing.

- Recognizing replies to any own output only admits a dialogue candidate. Preserve
  semantic addressedness/relevance assessment: a group reply anchor alone is not
  an explicit request. Commands and explicit mentions take precedence; skipped
  replies must not publish, append dialogue, or mutate user memory.
