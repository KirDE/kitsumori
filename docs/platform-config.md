# Platform configuration

The current format is version 2: one external file contains shared service/storage
settings, all identities, inline profiles/prompts/catalogues and deployment settings.
See [the architecture, configuration and migration guide](single-deployment-migration.md).
Version 1 is retained only for staged upgrades and legacy fixtures; do not add new
per-instance config files, directories, table prefixes or provisioned routes.
