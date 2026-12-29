# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- A single `php` module for Dagger 1.0 that reads `composer.json` and `composer.lock` and needs no code to configure.
- Checks: `php/composer-validate`, `php/test`, `php/commands`, `php/phpstan`, `php/phpcs`, `php/mago-lint` and `php/mago-analyze`. Checks take no arguments.
- Generators: `php/cs-fixer`, `php/rector` and `php/mago-format`. `dagger generate` applies their fixes, and `dagger check` runs each as `php/<generator>/stale`, which fails with the patch while fixes remain. A generator changes nothing when its tool is not configured or the `tools` setting leaves it out. From a subdirectory of the project, it covers that subdirectory only. A tool runs when its configuration file exists, or when the `tools` setting lists it.
- PHP version detection from `config.platform.php`, `require.php` and the `php` requirement of the packages of `composer.lock`, and a `version` setting to override it.
- PHP extensions from the `ext-*` requirements of `composer.json` and `composer.lock` and from the `extensions` setting, installed with php-extension-installer. Only the extensions compiled into every image from 8.1 to 8.6 are skipped, so `mbstring` is installed on 8.6.
- Settings: `path`, `version`, `base`, `extensions`, `packages`, `ini`, `environment`, `dependencies` (`LOCKED`, `LOWEST` or `HIGHEST`, in any case), `minimumStability`, `installFlags`, `globalPackages`, `composerAuth`, `tools`, `exclude`, `phpstanConfig`, `csFixerConfig`, `rectorConfig`, `phpcsConfig`, `magoConfig`, `phpstanArgs`, `rectorArgs`, `phpcsArgs`, `phpunitArgs`, `commands`, `setup` and `services`.
- A setting that would have no effect fails instead: `version` with `base`, whose image decides the PHP version, `minimumStability` with `LOCKED`, and an `environment` entry without `=`.
- Functions: `info`, `container`, `phpunit`, `coverage`, `phpstan-baseline` and `composer-audit`. `composer-audit` takes a `cacheKey` argument: a new value runs a new audit instead of returning the cached one.
- `phpunit` is a function that takes PHPUnit's arguments and returns its container, and the `php/test` check calls it without any. The `phpunitArgs` setting holds the arguments of the check, and of `phpunit` and `coverage` when they are called without any.
- Config settings (`phpstanConfig`, `csFixerConfig`, `rectorConfig`, `phpcsConfig`, `magoConfig`) name a configuration file other than the default ones, for the checks, the generators and the baseline function.
- `globalPackages` installs Composer packages globally, with their plugins allowed, before the project install. `minimumStability` sets `minimum-stability` for `LOWEST` and `HIGHEST`; `HIGHEST` runs `composer update --prefer-stable`, and `composer-validate` skips the lock check in both modes.
- A check or generator runs its tool from the project's `vendor/bin`, or from the `PATH` when the project does not have it, so a tool can come from `globalPackages` or from the `base` image.
- `setup` runs shell commands once the project is installed, such as the build of a cache or of assets. `info` names the `post-install-cmd` and `post-update-cmd` scripts that the install skips while `setup` is empty.
- `commands` lists shell commands of the project, such as the linters of its framework. The `php/commands` check runs them all, and names every one that fails with its output.
- `services` binds services, such as a database, to the project container under their hostname.
- `info` names a tool that `composer.json` requires but no configuration file enables, and so does the failure of a check that the `tools` setting lists.
- Dependencies install from the manifests before the sources are copied, with a Composer cache volume and a PHPStan cache volume per project. The two Mago checks and the Mago generator share one download of the `mago` binary.
- With `HIGHEST`, or with `LOCKED` and no `composer.lock`, the module asks Composer at every run which versions it would install, so a release published since the last run reaches the checks. The same answer keeps the install and the checks cached.
- A `tests` module and fixtures in `tests/fixtures`, run with `dagger check`, and a `lowest` environment run in CI with `dagger check --env lowest`.

### Changed

- The module targets Dagger 1.0, tested with the CLI v1.0.0, and `github.com/dagger/php-sdk` v1.9.0.
- Settings go in `dagger.toml` and are the arguments of the module constructor.
- The license is Apache-2.0.

### Removed

- The fluent builder: `withComposer()`, `withPie()`, `withPecl()`, `withSymfony()` and their `endXxx()` methods.
- The `phpstan` module. PHPStan runs from the project's own `vendor/bin/phpstan`.
- The `app` demo module.
