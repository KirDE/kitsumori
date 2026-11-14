# Universal engine repository

- This repository contains reusable engine code, not an inventory of live bots.
- Never hardcode concrete bot IDs, usernames, profile/persona names, administrator
  or destination chat IDs, endpoint paths, credential registry paths, or deployment
  identity lists in runtime code or CI.
- Keep real identities, tokens, personas, prompts, appearance and deployment routes
  in operator-owned external configuration. Discover profiles/instances dynamically.
- A new bot must be provisionable solely through external configuration and the
  existing generic provisioner, without PHP/CI edits or a new engine deployment.
- Synthetic fixture identities and synthetic profile text are allowed in tests.
  Retain the 20-arbitrary-instance provisioning/isolation regression.
- Preserve existing runtime policies, private data namespaces, activation, webhook
  secret checks and background-worker identity across migrations. Do not test by
  publishing synthetic Telegram messages or replaying historical moderation.
- See docs/single-deployment-migration.md for the current deployment contract.
