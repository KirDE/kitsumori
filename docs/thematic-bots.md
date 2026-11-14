# External profiles and bot capabilities

The former in-repository fixed-theme design is superseded by the
[registry-driven universal engine](single-deployment-migration.md).

Per-instance identities, module/profile selection, personas, prompt resources,
activation settings, appearance and deployment routes belong to private external
configuration. The engine discovers configured packages and registered identities;
adding instances does not require modifying PHP, CI or an allowlist in this repository.

The current transition document owns rollout, state preservation and rollback.
