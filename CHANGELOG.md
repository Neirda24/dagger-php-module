# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- A single `php` module for Dagger 1.0 that reads `composer.json` and `composer.lock` and needs no code to configure.
- Checks: `php/composer-validate`, `php/phpunit`, `php/phpstan` and `php/cs-fixer`. Checks take no arguments. A tool runs when its configuration file exists, or when the `tools` setting lists it.
- PHP version detection from `config.platform.php`, `require.php` and the `php` requirement of the packages of `composer.lock`, and a `version` setting to override it.
- PHP extensions from the `ext-*` requirements of `composer.json` and `composer.lock` and from the `extensions` setting, installed with php-extension-installer.
- Settings: `path`, `version`, `base`, `extensions`, `packages`, `ini`, `environment`, `dependencies` (`LOCKED`, `LOWEST`, `HIGHEST`), `installFlags`, `composerAuth`, `tools`, `exclude`, `phpunitArgs` and `phpstanArgs`.
- Functions: `info`, `container`, `cs-fixer-fix`, `coverage`, `phpstan-baseline` and `composer-audit`.
- Dependencies install from the manifests before the sources are copied, with a Composer cache volume and a PHPStan cache volume per project.
- A `tests` module and fixtures in `tests/fixtures`, run with `dagger check`.

### Changed

- The module targets Dagger 1.0 (v1.0.0-beta.31 or later) and `github.com/dagger/php-sdk` v1.5.0.
- Settings go in `dagger.toml` and are the arguments of the module constructor.
- The license is Apache-2.0.

### Removed

- The fluent builder: `withComposer()`, `withPie()`, `withPecl()`, `withSymfony()` and their `endXxx()` methods.
- The `phpstan` module. PHPStan runs from the project's own `vendor/bin/phpstan`.
- The `app` demo module.
