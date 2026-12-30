# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- A `php` module for Dagger 1.0 that reads `composer.json` and `composer.lock`, and takes its settings from `dagger.toml`. It is tested with the CLI v1.0.0 and `github.com/dagger/php-sdk` v1.9.0.
- Checks: `php/composer-validate`, `php/composer-audit`, `php/test`, `php/phpstan`, `php/phpcs`, `php/mago-lint`, `php/mago-analyze` and `php/commands`. `composer-audit` runs again at every `dagger check`, as a new advisory is not a change of the project.
- Generators: `php/cs-fixer`, `php/rector`, `php/mago-format` and `php/codegen`. `dagger generate` applies their fixes, and `dagger check` runs each as `php/<generator>/stale`, which fails with the patch while fixes remain. From a directory that is neither the project nor above it, one that has fixes to apply fails and says where to run it.
- A tool runs when its configuration file is at the root of the project, or when its default arguments are set. Its binary comes from the project's `vendor/bin`, then from `globalPackages`, then from the image.
- Every tool takes `--args` when it is called by hand, such as `dagger api call php phpstan --args=src/Mailer`. They replace its default arguments: the `phpunitArgs`, `phpstanArgs`, `phpcsArgs`, `csFixerArgs` and `rectorArgs` settings.
- Functions: `info`, `container`, `cache`, `phpunit`, `coverage`, `phpstan-baseline` and `php-version`. `phpunit` returns its container, and the `php/test` check calls it.
- PHPStan and PHP-CS-Fixer keep their cache from one run to the next, one per environment. Two runs on the same cache wait for each other.
- `cache` returns those caches, to save in `.dagger-php-cache` in the project. The tools start from this directory when the engine has no cache, such as in CI or after a reset of Docker.
- PHP version detection from `config.platform.php`, `require.php` and the `php` requirement of the packages of `composer.lock`, and a `version` setting to override it.
- PHP extensions from the `ext-*` requirements of `composer.json` and `composer.lock` and from the `extensions` setting, installed with php-extension-installer.
- `setup` runs shell commands once the project is installed. `info` names the `post-install-cmd` and `post-update-cmd` scripts that the install skips while `setup` is empty.
- `commands` lists shell commands of the project, such as the linters of its framework. The `php/commands` check runs them all, and names every one that fails.
- `codegen` lists shell commands that write files to commit, such as a generated documentation. The `php/codegen` generator runs them in parallel and returns all their changes, and fails when two of them change the same file.
- `services` binds services, such as a database, to the project container under their hostname.
- Settings of the environment: `path`, `version`, `base`, `extensions`, `packages`, `ini`, `environment`, `dependencies` (`LOCKED`, `LOWEST` or `HIGHEST`), `minimumStability`, `installFlags`, `globalPackages`, `composerAuth` and `exclude`. One that would have no effect fails instead: `version` with `base`, `minimumStability` with `LOCKED`, and an `environment` entry without `=`.
- An `exclude` pattern that starts with `!` takes back a path that the module leaves out by default, such as `!.dagger/modules/*/src`.
- When `composer.lock` does not decide the versions, the module asks Composer at every run which ones it would install, so a release published since the last run reaches the checks. The same answer keeps the install and the checks cached.
- A `tests` module and fixtures in `tests/fixtures`, run with `dagger check`.
