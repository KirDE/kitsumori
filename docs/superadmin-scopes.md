# Superadministrator scopes

The operator-owned platform configuration provides two additive rosters:

- `shared.superAdminIds`: global superadministrators of every current and future bot.
- `bots.<bot-id>.superAdminIds`: additional superadministrators of this bot only.

The resolved `superAdminIds` is the validated, deduplicated union. An absent or empty bot roster cannot revoke global authority. Local IDs never leak to other bots. Malformed global or local IDs fail validation; unrelated operational configuration retains shallow-merge semantics. No roster or real identity is hardcoded into the engine.

All existing consumers of `ChatSettings::superAdmins` and the resolved bot `adminIds` inherit the same authority, including chat settings, moderation protections, background workers and private-chat defaults. Telegram chat administrator status remains a separate current-chat grant, not a platform superadministrator grant.
