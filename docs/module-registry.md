# Installing and selecting modules

The engine owns the definitions in [ModuleRegistry](../Helpers/ModuleRegistry.php).
An operator selects module IDs in a profile or runtime policy. Configuration cannot
choose PHP files, class names or callback handlers.

## Adding a capability

Implement a subclass of [Module](../Modules/Module.php). Define its ID once as
the array key in `ModuleRegistry::DEFINITIONS`. The following example contributes
a command, a boolean switch, and a button namespace.

```php
'sample' => [
    'class' => Modules\SampleModule::class,
    'requires' => ['help'],
    'commands' => ['/sample'],
    'features' => ['sample_enabled' => ['default' => true, 'legacy' => false]],
    'callbacks' => ['sample|'],
],
```

Inherit `getName()` and `getCommands()` so dispatch, suggestions and help use the
same metadata. Implement `getDescription()` and `handle()`. Use `isEnabledForUser()`
for user visibility and enforce the action's permissions at execution time. Check
`$this->bot->chatFeatureEnabled('sample_enabled')` wherever the switch applies.
The settings panel uses the translation key `settings.sample_enabled`.

The registry rejects missing prerequisites, cycles, command or feature collisions
and overlapping callback prefixes before activation. A callback goes directly
to its owner. Validate the actor, chat and action, answer once and return `true`.
Returning `false` leaves acknowledgement to the dispatcher. Unknown and inactive
buttons receive an empty acknowledgement. The core owns `long_response|`.
`inactiveCallbacks` allows a narrowly scoped recovery action such as spam undo.
The handler still checks current permissions and the original moderation record.

`updates` lists extra Telegram update types consumed by the module. Include a
handler in the update pipeline before subscribing to a new type. Multiple modules
may consume the same update type.

## Defaults and compatibility

`default` selects modules for the built-in profile. `shared` adds modules and their
feature defaults to every profile, preserving explicit feature values. An explicit
runtime policy replaces the module list, including shared defaults. Registration
preserves the selected order. A module's `requires` entries must be explicitly
present in that list.

Each feature has a boolean `default`. Give new switches a `legacy` value to let
old database policies omit them during rollout. An explicit chat setting takes
precedence over the policy default while the owning module is active. Disabling
a module keeps stored preferences for later use. `order` controls the position
in the settings panel. `imagePolicy` identifies modules that can generate or
analyze images under the destination's AI policy.

[The registry test](../tests/test_module_registry.php) demonstrates a synthetic
module on one of two bots sharing a database, including chat settings, help,
commands, deactivated buttons and acknowledgement counts.
