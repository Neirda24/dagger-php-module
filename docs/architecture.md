# Architecture

This page describes the module as it is, then what changes when a feature it waits for lands upstream. Each feature says where it stands, what the module does today, and how the module uses it once it ships.

## Today

One module, `php`, exposes one object, `Php`. Its constructor reads the project's `composer.json` and the module settings, then builds the container: the PHP image, extensions, system packages, Composer, ini and environment, global Composer packages, the manifests, `composer install` or `composer update`, then the sources and the optimized autoloader. Each step is a layer, so a change to the sources reruns only the last two. When Composer picks the versions (`HIGHEST`, or `LOCKED` without `composer.lock`), the constructor first runs `composer update --no-install` with a value that changes at every run, and puts the hash of the lock it writes on the install: a new release reruns the install and the checks, and nothing else does. This relies on the engine running the constructor at every session, which it does because the constructor takes the `Workspace`; the checks are cached by the state of the object it returns.

| Role | Functions | Contract |
|---|---|---|
| Check | `composer-validate`, `phpstan`, `phpcs`, `mago-lint`, `mago-analyze` | No argument, returns `void`. A tool check passes as a no-op when its tool is not configured |
| Generator | `cs-fixer`, `rector`, `mago-format` | Returns the fixes as a `Changeset`, empty when its tool is not configured; `dagger check` runs its `stale` check |
| Function | `info`, `container`, `phpunit`, `coverage`, `phpstan-baseline`, `composer-audit` | Called with `dagger api call`, or from another module |

Another module calls it through its generated client, `Dagger\Clients\Php\Client::php(ws: ...)`, and reaches the core API through `Dagger\core()`. A matrix is a set of environments (`[env.<name>]` in `dagger.toml`), one per row, or one install of the module per project.

The module runs on the Dagger CLI v1.0.0-beta.32, locally and in CI, with `github.com/dagger/php-sdk` v1.5.0, which targets that version. The PHP library a module installs, `dagger/dagger` 1.0.0-beta.32 on Packagist, is built from php-sdk v1.4.1.

`dependencies` is a string setting, read in any case. An enum setting takes `'"LOWEST"'` in `dagger.toml` on v1.0.0-beta.31 and `"LOWEST"` on v1.0.0-beta.32, so a string keeps one form for both. It can become an enum without changing any `dagger.toml`, since v1.0.0-beta.32 reads member names in any case; `dagger module settings` would then list its values.

## Waiting on upstream

The PHP SDK lacks features that the Go, Python and TypeScript SDKs have. A change to the SDK's library (`sdk/src`) reaches a module only through the `dagger/dagger` package, which a Dagger release builds from a pinned php-sdk commit. A change to the SDK module itself (`mod.dang`, templates) reaches it as soon as `dagger.toml` pins the new php-sdk version. The branches below are on the fork `Neirda24/dagger-php-sdk` and are not proposed upstream yet.

### Cache policy: `#[Cache]`

- Where: branch `feat/cache-policy`.
- Today: the engine caches a function or check result with no expiry. `composer-audit` is a function, and its `cacheKey` argument runs a new audit when its value is new.
- Once upstream: `composer-audit` becomes a check with `#[Cache('24h')]`, so `dagger check` reports a new advisory within a day without any argument. Its `cacheKey` argument is marked `#[Deprecated]` in the release before, since a check takes no arguments.

### Default addresses: `#[DefaultAddress]`

- Where: branch `feat/default-address`.
- Today: Composer (`composer:2`) and the extension installer (`mlocati/php-extension-installer:2`) are fixed in the code. `base` is an optional container setting.
- Once upstream: two container settings, `composer` and `extensionInstaller`, default to those addresses, so a project can pin them or pull them from a mirror. `base` keeps no default address, since its default depends on `version`.

### Deprecation: `#[Deprecated]`

- Where: branch `feat/deprecated`.
- Today: a renamed or removed setting or function changes in a major release, announced in the changelog.
- Once upstream: a rename or a removal first ships with `#[Deprecated('Use …')]` on the old name, which `dagger functions` and `dagger module settings` show, then goes in the next major release. The first use is `composer-audit`'s `cacheKey`.

### Checks return `void`

- Where: branch `fix/check-must-return-void`. Generation refuses a check that does not return `void`, as the engine already does at load.
- Today and once upstream: every check of the module returns `void` and runs its container with `sync()`. Nothing changes.

### Collections

- Where: branch `feat/collections`. It adds `#[Collection]`, `#[Keys]`, `#[Get]` and `#[Delta]`, the names the Java and TypeScript SDKs use, and lets a check require its enclosing collection. Upstream has nothing: no issue in dagger/php-sdk or dagger/dagger asks for them, and dagger/dagger#14449 brought collections to the Go, Python, TypeScript and Dang SDKs only. On v1.0.0-beta.32, a collection's selection flags work only for a module installed in `dagger.toml`, not with `-m`.
- Today: environments express the rows that differ in settings, and one install per project or per PHP version expresses the rest.
- Once upstream:
  - `versions`: a collection keyed by a new `versions` setting, empty by default so that `dagger check` keeps its cost. Its item, `Version`, carries the same checks as `Php`, plus `phpunit` and `container`. `dagger check --php-version=8.4` runs one version, `dagger call --php-version=8.4 phpunit` tests on it, and a CI matrix gets one job per key. It replaces the install-per-version recipe.
  - `projects`: a collection of the directories that hold a `composer.json`, or of a setting, for a monorepo. It replaces the install-per-project recipe.
  - Not collections: dependency sets stay environments, since their rows differ in several settings. Tools stay flat checks, since a tool dimension moves `php/phpstan` to another path and breaks `check.skip`. PHPUnit suites stay `phpunit --args=--testsuite,<name>`.
- Until then:
  - The flat checks keep their paths: collections add paths and remove none.
  - The names `versions`, `projects` and `version`, and the classes `Version` and `Project`, stay free.
  - New settings are additive, with empty defaults.
  - Detection and build move out of the `Php` constructor into a plain class, so that an item reuses them.
- Upstream risks: dagger/dagger#15044, where a filtered selection under a function that takes a `Workspace`, as `Php` does, never hits the cache across sessions; and dagger/dagger#15269, which may remove custom functions from collections, so the logic stays on the items.
