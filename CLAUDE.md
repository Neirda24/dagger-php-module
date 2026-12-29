# Dagger PHP Module — Project Context

## Overview

A Dagger module that runs a PHP project's toolchain (Composer, PHPUnit, PHPStan, PHP-CS-Fixer, Rector, PHP_CodeSniffer, Mago) as Dagger checks and generators. PHP-CS-Fixer, Rector and `mago format` are generators. It stays framework-agnostic: nothing specific to Symfony, Laravel or another framework. It targets Dagger 1.0, with the CLI v1.0.0 locally and in CI, and the PHP SDK `github.com/dagger/php-sdk` v1.9.0. User documentation is in `README.md`. The target architecture, and what waits on upstream, is in `docs/architecture.md`: update it when an upstream feature lands or a plan changes.

## Layout

```
dagger-php-module/
├── dagger.toml                  # workspace: installs php (on tests/fixtures/library), tests, the PHP SDK
├── dagger.lock                  # pinned image digests (dagger lock update)
├── php/                         # the module
│   ├── src/Php.php              # settings, checks, generators, functions
│   ├── src/ProjectContainer.php # the layers of the container, in caching order
│   ├── src/ComposerProject.php  # what composer.json and composer.lock say: PHP version, extensions, directories
│   ├── src/Dependencies.php     # enum of the dependencies setting, and its Composer commands
│   ├── src/Stability.php        # enum of the minimumStability setting
│   └── dagger-module.toml
├── docs/architecture.md        # target architecture: what waits on upstream, and how the module uses it
├── .dagger/modules/tests/       # test module: calls php as a client against the fixtures
└── tests/fixtures/              # library, minimal, failing (a violation for every tool), quality (clean Rector, phpcs, Mago)
```

## Commands

```bash
dagger check                     # run everything: the tests module is the test suite
dagger check tests               # only the tests of the module
dagger check -l                  # list the checks
dagger api call php info         # what the module detects on the project set in dagger.toml
dagger api call php phpstan --args=src                      # one tool, with precise arguments
dagger api call php --source=./tests/fixtures/failing info  # the same on another fixture
dagger generate dagger-php-sdk/generate -y                  # regenerate the SDK/client code after changing a module's signature
```

Run that last command after any change to the constructor, a function signature or an attribute, before `dagger check`. A plain `dagger generate -y` fails there: it also runs the generators of `php`, whose generated code no longer matches.

A setting with a closed list of values is an enum (`#[DaggerObject]`): Dagger reads it in any case, and refuses another value with the list of valid ones.

## Design rules

- Work in progress: no version is tagged and nobody uses the module. Rename or remove a setting or a function outright, without a deprecation or an upgrade note. This rule goes with the first tag.
- Settings are constructor arguments of `Php`; one that a function needs later is promoted, without `readonly`, which the SDK cannot restore. A new setting is a new argument with `#[Doc]`, and goes in the README settings table and the CHANGELOG.
- The constructor only reads files (`entries`, `file()->contents()`) and builds a lazy container: nothing executes until a check or function asks for a result. The one exception is `ProjectContainer::resolve()`, which asks Composer for the versions to install when `composer.lock` does not decide them.
- One rule for every tool. It runs when its configuration file is at the project root or its `<tool>Args` setting is set, else its check passes and its generator changes nothing (Dagger has no "skipped" status). Its function takes an optional `args`, which replaces the setting. No other setting per tool: a configuration file elsewhere is an argument, and leaving a check out is `check.skip`. Mago has no `Args` setting: its three commands take different options, which `mago.toml` holds.
- A check returns `void`, and its arguments are optional: `dagger check` passes none, `dagger api call` can. PHPUnit has a function apart, `phpunit`, because its container gives the output and the reports; the `test` check calls it.
- A fixer is a generator (`#[Generate]`) that returns a Changeset, never a check: `dagger check` runs it as `<name>/stale`. A client receives a `Generator`, with `stale()` and `changeset()`: a test asserts on `stale()`. The CLI applies the Changeset from the current directory and nothing above it, so from below or outside the project a generator with changes to apply throws: an empty Changeset would read as clean code.
- The module names no framework. A framework-specific need goes through a generic setting (`commands`, `generatorCommands`, `setup`, `globalPackages`, `environment`, the arguments of a tool).
- One `sync()` per check, but for `commands`, which runs one per command to report them all.
- No fluent builder and no sub-objects. Each module function call starts a PHP process, so chained calls would pay that cost at every step.
- Layer order is for caching: packages, extensions, then `globalPackages`, then what Composer reads (`composer.json`, `composer.lock`, `auth.json`, the path repositories of the project) and `composer install --no-scripts --no-autoloader`, then the Mago binary, then the sources, then `dump-autoload`, then the `setup` commands, then the `services` bindings: a cached `setup` layer must not have written to a service. Editing a source file must not invalidate the install or the Mago binary.
- `vendor/bin` enters the `PATH` after `dump-autoload` only: a project that requires `composer/composer` has a `vendor/bin/composer` that does not run before.
- A function or check result is cached with no expiry, except when it takes the `Workspace`. That is how `composer-audit` runs at every call, with a random variable so that its command does too.

## Daggerverse standards

- `#[Doc]` on every class, function and parameter.
- `#[ListOfType(...)]` on every `array` parameter, with a `@param list<...>` docblock.
- Code comments follow the global budget: one-line docblocks, no history.

## Tests

Add a fixture under `tests/fixtures/` and a `#[DaggerFunction, Check]` method in `.dagger/modules/tests/src/Tests.php`. The tests module calls `php` through the generated client (`Dagger\Clients\Php\Client`), passing the fixture as `source` and the workspace explicitly. Then run `dagger check`.
