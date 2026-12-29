# Dagger PHP Module — Project Context

## Overview

A Dagger module that runs a PHP project's toolchain (Composer, PHPUnit, PHPStan, PHP-CS-Fixer, Rector, PHP_CodeSniffer, Mago) as Dagger checks and generators. PHP-CS-Fixer, Rector and `mago format` are generators. It stays framework-agnostic: nothing specific to Symfony, Laravel or another framework. It targets Dagger 1.0, with the CLI v1.0.0 locally and in CI, and the PHP SDK `github.com/dagger/php-sdk` v1.9.0. User documentation is in `README.md`. The target architecture, and what waits on upstream, is in `docs/architecture.md`: update it when an upstream feature lands or a plan changes.

## Layout

```
dagger-php-module/
├── dagger.toml                  # workspace: installs php (on tests/fixtures/library), tests, the PHP SDK; env lowest
├── dagger.lock                  # pinned image digests (dagger lock update)
├── php/                         # the module
│   ├── src/Php.php              # constructor (settings), checks, generators, functions
│   ├── src/ComposerProject.php  # PHP version, extensions and tool packages from composer.json / composer.lock
│   ├── src/Dependencies.php     # enum of the dependencies setting: LOCKED / LOWEST / HIGHEST
│   ├── src/Stability.php        # enum of the minimumStability setting
│   └── dagger-module.toml
├── docs/architecture.md        # target architecture: what waits on upstream, and how the module uses it
├── .dagger/modules/tests/       # test module: calls php as a client against the fixtures
└── tests/fixtures/              # library, minimal, failing (a violation for every tool), quality (clean Rector, phpcs, Mago)
```

## Commands

```bash
dagger check -l                  # list the checks (php/*, php/*/stale and tests/*)
dagger generate -l               # list the generators: php/cs-fixer, php/rector, php/mago-format, dagger-php-sdk/generate
dagger check                     # run everything: the tests module is the test suite
dagger check tests               # only the tests of the module
dagger check --env lowest        # everything with dependencies LOWEST, as CI does
dagger api call php info         # what the module detects on the project set in dagger.toml
dagger api call php phpunit --args=--filter,X stdout   # some tests of that project; php/test runs them all
dagger generate -y               # regenerate the SDK/client code after changing a module's signature, and run php's generators on tests/fixtures/library
```

Run `dagger generate -y` after any change to the constructor, a function signature or an attribute, before `dagger check`.

A setting with a closed list of values is an enum (`#[DaggerObject]`): Dagger reads it in any case, and refuses another value with the list of valid ones.

## Design rules

- Settings are constructor arguments of `Php`. A new setting is a new argument with `#[Doc]`, and goes in the README settings table and the CHANGELOG.
- The constructor only reads files (`entries`, `file()->contents()`) and builds a lazy container: nothing executes until a check or function asks for a result. The one exception is `resolve()`, which asks Composer for the versions to install when `composer.lock` does not decide them.
- A check takes no arguments: `dagger check` cannot pass any. A tool that needs per-run arguments, such as PHPUnit, is a function that takes them, and its check calls that function without any for the global pass. A setting (`phpunitArgs`) holds the project's default arguments, which the caller's replace. Fixed arguments of a tool that has no function are settings added to every run (`phpstanArgs`, `rectorArgs`, `phpcsArgs`).
- A fixer is a generator (`#[Generate]`) that returns a Changeset, never a check: `dagger check` runs it as `<name>/stale`. A client receives a `Generator`, with `stale()` and `changeset()`: a test asserts on `stale()`. It returns an empty Changeset when its tool is not configured or left out of `tools`. Its Changeset is relative to the invocation directory (`Workspace::cwd()`): from below the project root, it covers that subdirectory only, and from outside the project it is empty.
- A check or generator runs when its configuration file exists at the project root, or when its config setting (`phpstanConfig`, `csFixerConfig`, `rectorConfig`, `phpcsConfig`, `magoConfig`) names one; the setting is passed to the tool, never checked in the constructor. A check or generator is part of the `tools` setting.
- The module names no framework. A framework-specific need goes through a generic setting (`commands`, `setup`, `globalPackages`, `environment`, a config setting).
- One `sync()` per check, but for `commands`, which runs one per command to report them all. A check that has nothing to run returns without failing (Dagger has no "skipped" status); `info` and the `tools` setting expose what runs.
- No fluent builder and no sub-objects. Each module function call starts a PHP process, so chained calls would pay that cost at every step.
- Layer order is for caching: tools and extensions, then `globalPackages`, then the manifests (`composer.json`, `composer.lock`, `auth.json`) copied file by file with `withFile` (a `withDirectory` with `include` would key the layer on the whole project, and the PHP client cannot pass the list of files `withFiles` takes) and `composer install --no-scripts --no-autoloader`, then `mago --version` when a Mago check or generator can run, then the sources, then `dump-autoload`, then the `setup` commands, then the `services` bindings: a cached `setup` layer must not have written to a service. The Mago wrapper needs an autoloader to download its binary: the warm-up dumps a vendor-only one from a copy of `composer.json` without `autoload` and `autoload-dev`, whose paths come with the sources (a `classmap` on a missing path makes `dump-autoload` fail). Editing a source file must not invalidate the install or the Mago binary.
- A function or check result is cached with no expiry. A time-dependent result (`composer audit`) is a function with an argument that enters its cache key (`cacheKey`), because a check takes no arguments.

## Daggerverse standards

- `#[Doc]` on every class, function and parameter.
- `#[ListOfType('string')]` on every `array` parameter, with a `@param list<string>` docblock.
- Code comments follow the global budget: one-line docblocks, no history.

## Tests

Add a fixture under `tests/fixtures/` and a `#[DaggerFunction, Check]` method in `.dagger/modules/tests/src/Tests.php`. The tests module calls `php` through the generated client (`Dagger\Clients\Php\Client`), passing the fixture as `source` and the workspace explicitly. Then run `dagger check`.
