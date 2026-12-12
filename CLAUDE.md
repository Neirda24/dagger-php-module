# Dagger PHP Module — Project Context

## Overview

A Dagger module that runs a PHP project's toolchain (Composer, PHPUnit, PHPStan, PHP-CS-Fixer) as Dagger checks. It stays framework-agnostic: nothing specific to Symfony, Laravel or another framework. It targets Dagger 1.0 (CLI v1.0.0-beta.31 or later) and the PHP SDK `github.com/dagger/php-sdk` v1.5.0. User documentation is in `README.md`.

## Layout

```
dagger-php-module/
├── dagger.toml                  # workspace: installs php (on tests/fixtures/library), tests, the PHP SDK
├── dagger.lock                  # pinned image digests (dagger lock update)
├── php/                         # the module
│   ├── src/Php.php              # constructor (settings), checks, functions
│   ├── src/ComposerProject.php  # PHP version and extensions from composer.json / composer.lock
│   ├── src/Dependencies.php     # enum LOCKED / LOWEST / HIGHEST
│   └── dagger-module.toml
├── .dagger/modules/tests/       # test module: calls php as a client against the fixtures
└── tests/fixtures/              # library, minimal, failing
```

## Commands

```bash
dagger check -l                  # list the checks (php/* and tests/*)
dagger check                     # run everything: the tests module is the test suite
dagger check tests               # only the tests of the module
dagger api call php info         # what the module detects on the project set in dagger.toml
dagger generate -y               # regenerate the SDK/client code after changing a module's signature
```

Run `dagger generate -y` after any change to the constructor, a function signature or an attribute, before `dagger check`.

## Design rules

- Settings are constructor arguments of `Php`. A new setting is a new argument with `#[Doc]`, and goes in the README settings table and the CHANGELOG.
- The constructor only reads files (`entries`, `file()->contents()`) and builds a lazy container. It never runs a command: nothing executes until a check or function asks for a result.
- A check takes no arguments: `dagger check` cannot pass any. Arguments of a tool are settings (`phpunitArgs`, `phpstanArgs`).
- One `sync()` per check. A check that has nothing to run returns without failing (Dagger has no "skipped" status); `info` and the `tools` setting expose what runs.
- No fluent builder and no sub-objects. Each module function call starts a PHP process, so chained calls would pay that cost at every step.
- Layer order is for caching: tools and extensions, then the manifests (`composer.json`, `composer.lock`, `auth.json`) copied file by file with `withFile` (a `withDirectory` with `include` would key the layer on the whole project) and `composer install --no-scripts --no-autoloader`, then the sources, then `dump-autoload`. Editing a source file must not invalidate the install.
- A function result is cached with no expiry, so anything time-dependent (`composer audit`) is a function, not a check.

## Daggerverse standards

- `#[Doc]` on every class, function and parameter.
- `#[ListOfType('string')]` on every `array` parameter, with a `@param list<string>` docblock.
- Code comments follow the global budget: one-line docblocks, no history.

## Tests

Add a fixture under `tests/fixtures/` and a `#[DaggerFunction, Check]` method in `.dagger/modules/tests/src/Tests.php`. The tests module calls `php` through the generated client (`Dagger\Clients\Php\Client`), passing the fixture as `source` and the workspace explicitly. Then run `dagger check`.
