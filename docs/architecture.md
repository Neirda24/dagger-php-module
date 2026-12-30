# Architecture

This page describes the module as it is, then what changes when a feature it waits for lands upstream. Each feature says where it stands, what the module does today, and how the module uses it once it ships.

## Today

One module, `php`, exposes one object, `Php`. Its constructor reads the project's `composer.json` and the module settings, then builds the container in layers, from the one that changes least to the one that changes most (`ProjectContainer`): PHP and its extensions, global Composer packages, the dependencies, the sources, the autoloader, the `setup` commands. The `services` are bound last. When `composer.lock` does not decide the versions, the constructor first runs `composer update --no-install` with a value that changes at every run, and puts the hash of the lock it writes on the install: a new release reruns the install and the checks, and nothing else does. This relies on the engine running the constructor at every session, which it does because the constructor takes the `Workspace`; the checks are cached by the state of the object it returns.

| Role | Functions | Contract |
|---|---|---|
| Check | `composer-validate`, `composer-audit`, `test`, `commands`, `phpstan`, `phpcs`, `mago-lint`, `mago-analyze` | Returns `void`, and passes without running anything when its tool is not configured |
| Generator | `cs-fixer`, `rector`, `mago-format`, `codegen` | Returns the changes as a `Changeset`, empty when its tool or its setting is not configured; `dagger check` runs its `stale` check |
| Function | `info`, `container`, `cache`, `phpunit`, `coverage`, `phpstan-baseline`, `php-version` | Called with `dagger api call`, or from another module |

Every tool takes an optional `args`, which replaces the `<tool>Args` setting. `dagger check` passes none, so it does the global pass that the project configures; `dagger api call` runs the same tool on a part of the project.

Another module calls it through its generated client, `Dagger\Clients\Php\Client::php(ws: ...)`, and reaches the core API through `Dagger\core()`. A matrix is a set of environments (`[env.<name>]` in `dagger.toml`), one per row, or one install of the module per project.

The module runs on the Dagger CLI v1.0.0, locally and in CI, with `github.com/dagger/php-sdk` v1.9.0, which targets that version and refuses to generate on an older engine. The PHP library a module installs is `dagger/dagger` 1.0.0 on Packagist.

## Waiting on upstream

The PHP SDK lacks features that the Go, Python and TypeScript SDKs have. A change to the SDK's library (`sdk/src`) reaches a module only through the `dagger/dagger` package, which a Dagger release builds from a pinned php-sdk commit. A change to the SDK module itself (`mod.dang`, templates) reaches it as soon as `dagger.toml` pins the new php-sdk version. The branches below are on the fork `Neirda24/dagger-php-sdk`.

### Cache policy: `#[Cache]`

- Where: branch `feat/cache-policy`.
- Today: the engine caches a function or check result with no expiry, unless it takes the `Workspace`. `composer-audit` takes it, so it asks Packagist at every run.
- Once upstream: `composer-audit` carries `#[Cache('1h')]` and no longer takes the `Workspace`.

### Default addresses: `#[DefaultAddress]`

- Where: branch `feat/default-address`.
- Today: Composer (`composer:2`) and the extension installer (`mlocati/php-extension-installer:2`) are fixed in the code. `base` is an optional container setting.
- Once upstream: two container settings, `composer` and `extensionInstaller`, default to those addresses, so a project can pin them or pull them from a mirror. `base` keeps no default address, since its default depends on `version`.

### Lists of objects

- Where: [dagger/php-sdk#71](https://github.com/dagger/php-sdk/pull/71) for the client, [dagger/dagger#14324](https://github.com/dagger/dagger/pull/14324) for the settings, both open.
- Today: a PHP module that passes `services` to this one passes their IDs, `codegen` merges its Changesets by their IDs, and `dagger module settings` does not show the `services` setting, which is written by hand.
- Once upstream: a PHP module passes the services themselves, `codegen` passes the Changesets, and `dagger module settings php services …` works.

### Check reports

- Where: [dagger/dagger#13991](https://github.com/dagger/dagger/issues/13991), open, with no design yet. The more general "return an error and a value" is [discussion 12230](https://github.com/dagger/dagger/discussions/12230).
- Today: a check returns `void`. The engine has a `Check.report` field, which nothing fills. A failed PHPUnit run therefore exports nothing, and the README gives a Dagger script that exports the reports, then exits with the code of PHPUnit.
- Once upstream: the `test` check carries its JUnit and coverage reports, and the script leaves the README.

### Collections

- Where: branch `feat/collections`. It adds `#[Collection]`, `#[Keys]`, `#[Get]` and `#[Delta]`, the names the Java and TypeScript SDKs use, and lets a check require its enclosing collection. Upstream has nothing: no issue in dagger/php-sdk or dagger/dagger asks for them, and dagger/dagger#14449 brought collections to the Go, Python, TypeScript and Dang SDKs only. On v1.0.0-beta.32, a collection's selection flags work only for a module installed in `dagger.toml`, not with `-m`.
- Today: environments express the rows that differ in settings, and one install per project or per PHP version expresses the rest.
- Once upstream:
  - `versions`: a collection keyed by a new `versions` setting, empty by default so that `dagger check` keeps its cost. Its item, `Version`, carries the same checks as `Php`, plus `phpunit` and `container`. `dagger check --php-version=8.4` runs one version, `dagger call --php-version=8.4 phpunit` tests on it, and a CI matrix gets one job per key. It replaces the install-per-version recipe.
  - `projects`: a collection of the directories that hold a `composer.json`, or of a setting, for a monorepo. It replaces the install-per-project recipe.
  - Not collections: dependency sets stay environments, since their rows differ in several settings. Tools stay flat checks, since a tool dimension moves `php/phpstan` to another path and breaks `check.skip`. PHPUnit suites stay `phpunit --args=--testsuite,<name>`.
- Upstream risks: dagger/dagger#15044, where a filtered selection under a function that takes a `Workspace`, as `Php` does, never hits the cache across sessions; and dagger/dagger#15269, which may remove custom functions from collections, so the logic stays on the items.
