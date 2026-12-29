# PHP

The PHP module runs Composer, PHPUnit, PHPStan, PHP-CS-Fixer, Rector, PHP_CodeSniffer and Mago on any PHP project. It reads `composer.json` and `composer.lock` to pick the PHP version and the extensions, installs the dependencies, and runs a check or a generator for every tool whose configuration file it finds. PHP-CS-Fixer, Rector and `mago format` are generators: `dagger generate` applies their fixes, and `dagger check` fails while fixes remain. The `php/test` check runs the whole test suite, and the `phpunit` function part of it: see [Run the tests](#run-the-tests).

## Requirements

The module needs the Dagger CLI v1.0.0 or later.

```shell
curl -fsSL https://dl.dagger.io/dagger/install.sh | sh
```

## Add it to your workspace

```shell
dagger module install github.com/Neirda24/dagger-php-module/php@main
```

No version is tagged yet, so the examples use `@main`. Releases will be tagged, and you should pin one when they are.

A project that still has the `dagger.json` of Dagger 0.x runs `dagger workspace migrate` first.

## Quick start

Run these commands from the root of your project, next to `composer.json`.

```shell
dagger api call php info          # what the module found and what each check and generator will run
dagger check -l                   # list the checks
dagger check                      # run every check
dagger check --since=main         # run the checks that your changes since main affect
dagger check -i                   # run the checks, open an interactive shell where one fails
dagger generate                   # apply the PHP-CS-Fixer, Rector and Mago format fixes, after a preview
dagger check php/test             # run the tests only
dagger shell php/container        # open a shell in the project container
```

`info` runs no tool. Start with it when a check or a generator does not do what you expect.

## Checks

| Check | Runs | Runs when |
| --- | --- | --- |
| `php/composer-validate` | `composer validate --no-check-publish`, plus `--no-check-lock` with `LOWEST` and `HIGHEST` | A `composer.json` exists. Without one the check fails and names the `path` setting |
| `php/test` | The `phpunit` function, without arguments | `phpunit.xml`, `phpunit.dist.xml` or `phpunit.xml.dist` exists, or `phpunitArgs` is set. See [Run the tests](#run-the-tests) |
| `php/commands` | Each command of the `commands` setting | `commands` is set. See [Run the commands of your project](#run-the-commands-of-your-project) |
| `php/phpstan` | `vendor/bin/phpstan analyse --no-progress` | `phpstan.neon`, `phpstan.neon.dist` or `phpstan.dist.neon` exists, or `phpstanConfig` is set |
| `php/phpcs` | `vendor/bin/phpcs -q` | `.phpcs.xml`, `phpcs.xml`, `.phpcs.xml.dist` or `phpcs.xml.dist` exists, or `phpcsConfig` is set |
| `php/mago-lint` | `vendor/bin/mago lint` | A Mago configuration file exists, or `magoConfig` is set |
| `php/mago-analyze` | `vendor/bin/mago analyze` | Same as `mago-lint` |
| `php/cs-fixer/stale` | The `cs-fixer` generator | See [Generators](#generators) |
| `php/rector/stale` | The `rector` generator | See [Generators](#generators) |
| `php/mago-format/stale` | The `mago-format` generator | See [Generators](#generators) |

Mago reads the first of `mago.toml`, `mago.yaml`, `mago.yml`, `mago.json`, `mago.dist.toml`, `mago.dist.yaml`, `mago.dist.yml` and `mago.dist.json`, and so does the module. It has two checks and a generator. A project that uses Mago only to format its code skips the two checks:

```shell
dagger workspace config modules.php.check.skip mago-lint,mago-analyze
```

The command adds this table to `dagger.toml`, which you can also write by hand:

```toml
[modules.php.check]
skip = ["mago-lint", "mago-analyze"]
```

`dagger check -l` prints the same check as `Php.magoLint`. `check.skip` takes the `mago-lint` form only. Dagger ignores a name that matches no check, without an error: `dagger check -l` shows what remains.

```shell
dagger check php/phpstan          # one check
dagger check 'php/mago-*'         # a pattern
```

A tool whose configuration file is missing is skipped: its check passes, as Dagger has no "skipped" status, and its generator changes nothing. Use `info` to see what runs, and the `tools` setting to require tools (see [Settings](#settings)).

A tool runs from the project's `vendor/bin`, or from the `PATH` when the project does not have it: a tool that you keep out of `require-dev` goes in `globalPackages`, or in the `base` image.

```toml
[modules.php.settings]
globalPackages = ["friendsofphp/php-cs-fixer"]
```

A configured tool that is in neither fails with a message naming the Composer package to add.

## Generators

| Generator | Runs | Runs when |
| --- | --- | --- |
| `php/cs-fixer` | `vendor/bin/php-cs-fixer fix` | `.php-cs-fixer.php` or `.php-cs-fixer.dist.php` exists, or `csFixerConfig` is set |
| `php/rector` | `vendor/bin/rector process --no-progress-bar` | `rector.php` or `rector.dist.php` exists, or `rectorConfig` is set |
| `php/mago-format` | `vendor/bin/mago format` | A Mago configuration file exists, or `magoConfig` is set |

A generator runs its tool on a copy of the project and returns the files the tool changes. It writes nothing by itself.

```shell
dagger generate                   # every generator: preview the changes, then confirm
dagger generate -y                # apply the changes without asking
dagger generate php/rector        # one generator
dagger generate -l                # list the generators
```

`dagger check` runs each generator as a check named after it, such as `php/rector/stale`. The check fails while the generator has changes to apply, and shows them as a patch. `dagger check --generated=false` leaves out these checks for one run.

When two generators change the same file, `dagger generate` refuses to merge their changes. Run them one at a time: `dagger generate php/rector`, then `dagger generate php/cs-fixer`.

To keep a generator out of `dagger generate`, and its `stale` check out of `dagger check`, skip it:

```shell
dagger workspace config modules.php.generate.skip cs-fixer
```

The command adds this table to `dagger.toml`:

```toml
[modules.php.generate]
skip = ["cs-fixer"]
```

Dagger applies the changes of a generator relative to the directory you run it from, and they cannot reach a file above that directory. Run from the project root or above it, a generator covers the whole project. Run from a subdirectory of the project, such as `src`, it covers that subdirectory only, and so does its `stale` check. Run from a directory outside the project, it changes nothing.

The `rector` generator returns every file Rector writes in the project: when the Rector configuration puts its cache inside the project with `withCache()`, the cache files come back as added paths. Keep the Rector cache outside the project, as its default `/tmp/rector_cached_files` does.

## Run the tests

`dagger check` runs the tests with the other checks: `php/test` calls the `phpunit` function without arguments. A check takes none, so call the function yourself to run part of the suite.

```shell
dagger check php/test                                               # the whole suite
dagger api call php phpunit stdout                                  # the same run, with PHPUnit's report when the tests pass too
dagger api call php phpunit --args=--filter,CalculatorTest stdout   # one test class
```

The `phpunitArgs` setting holds the arguments of your project. The check uses them, and so do `phpunit` and `coverage` when you call them without `--args`.

```toml
[modules.php.settings]
phpunitArgs = ["--testsuite", "unit"]
```

`--args` replaces `phpunitArgs`, it does not add to them: with the setting above, `--args=--testsuite,integration` runs the integration suite alone.

`--args` splits its value on commas. An argument that holds one goes between double quotes: `--args='"--filter=/a{1,2}/"'`.

`phpunit terminal` opens no shell when a test fails. To debug, open one with `dagger shell php/container` and run `vendor/bin/phpunit` by hand.

`dagger api call php phpunit` exits with an error when a test fails; it needs no trailing `sync` or `stdout`. It requires no PHPUnit configuration file, so a path in `--args` works without one.

A project that does not want its tests in `dagger check` skips the check. One that runs them with another tool than PHPUnit also gives the command of that tool to the [`commands` setting](#run-the-commands-of-your-project):

```toml
[modules.php.settings]
commands = ["vendor/bin/pest"]

[modules.php.check]
skip = ["test"]
```

## Run the commands of your project

The linters of your framework, or a script of your project, need no code: list their commands.

```toml
[modules.php.settings]
commands = [
  "php bin/console lint:yaml config --parse-tags",
  "php bin/console lint:twig templates",
  "php bin/console lint:container",
]
```

`dagger check` runs them as one check, `php/commands`, one after the other in the project container. Each command is a shell line that starts from the same container, so it does not see what another one wrote. A command that fails does not stop the next ones: the check names all those that failed, each with its output.

To run one command by hand, use the same container:

```shell
dagger shell php/container -c 'php bin/console lint:yaml config'
```

A command that passes does not run again until a file or a setting of the project changes. Keep out of `commands` one whose result changes with time, such as `composer audit`.

## Functions

These are neither checks nor generators. They run on demand.

| Command | What it does |
| --- | --- |
| `dagger api call php info` | Prints what the module detected and what each check and generator will run |
| `dagger shell php/container` | Opens a shell in the project container, with PHP, the extensions and the dependencies installed. `-c` runs one command instead |
| `dagger api call php phpunit --args=--filter,CalculatorTest stdout` | Runs PHPUnit with these arguments, or with `phpunitArgs` when there are none |
| `dagger api call php coverage export --path=coverage` | Runs PHPUnit with coverage and exports the HTML report and `clover.xml`. Needs `pcov` or `xdebug` in `extensions` |
| `dagger api call php phpstan-baseline export --path=phpstan-baseline.neon` | Generates a PHPStan baseline of the current errors |
| `dagger api call php composer-audit stdout` | Runs `composer audit --locked` |

Dagger caches the result of a function with no expiry, as it does the result of a check. Run again on the same `composer.lock`, `composer-audit` returns the advisories of its first run. Its `--cache-key` argument takes any value, and a value the cache has not seen runs a new audit. The date gives one audit a day:

```shell
dagger api call php composer-audit --cache-key=$(date +%F) stdout
```

`composer audit` is a function and not a check because a check takes no arguments.

Checks and generators take no arguments: the `phpstanArgs`, `rectorArgs` and `phpcsArgs` settings pass extra arguments to their tools. `phpunit` and `coverage` take `--args`, and `phpunitArgs` is their default. `phpstan-baseline` uses the same configuration file as the `phpstan` check.

## What the module detects

- **Project directory.** The `path` setting, relative to the workspace root. Empty: the directory of the nearest `composer.json` above the current directory, or the workspace root if there is none.
- **PHP version.** The `version` setting. Otherwise `config.platform.php` of `composer.json`, then the lowest minor version, from 8.1 to 8.6, that `require.php` and the `php` requirement of every package in `composer.lock` allow (the lock counts only when `dependencies` is `LOCKED`). With no requirement at all, 8.5. When no version from 8.1 to 8.6 fits, every check fails and asks for the `version` setting.
- **Extensions.** Every `ext-*` of `require` and `require-dev`, and of the packages in `composer.lock`, plus the `extensions` setting, installed with [mlocati/php-extension-installer](https://github.com/mlocati/docker-php-extension-installer). Extensions compiled into every official image from 8.1 to 8.6 are not installed. `mbstring` is not one of them: `php:8.6-cli` lacks it.
- **Image.** `php:<version>-cli`, unless the `base` setting gives another container. `git` and `unzip` are always installed, plus the `packages` setting.
- **Excluded paths.** `vendor`, `.dagger`, `.git` and `node_modules` never enter the container, nor, when the project is read from the workspace, the files `.gitignore` excludes. The `exclude` setting adds more.
- **Binaries.** Tools run from `config.bin-dir` of `composer.json`, `vendor/bin` by default, then from the `PATH`, which holds the binaries of `globalPackages`.
- **Configuration files.** Each check and generator looks for its configuration file at the project root, in the order of the [checks](#checks) and [generators](#generators) tables. A config setting such as `phpstanConfig` names another file and passes it to the tool (`--configuration`, `--config` or `--standard`). The module does not check that the file exists: the tool reports it.
- **Required but not configured.** When `require` or `require-dev` lists `phpunit/phpunit`, `phpstan/phpstan`, `friendsofphp/php-cs-fixer`, `php-cs-fixer/shim`, `rector/rector`, `squizlabs/php_codesniffer` or `carthage-software/mago` and no configuration file is found, `info` says so on the tool's row, for example `not configured (no phpstan.neon, phpstan.neon.dist, phpstan.dist.neon): phpstan/phpstan is required, add a configuration file to run it`. The check still passes and the generator changes nothing, unless the `tools` setting lists it.
- **Composer scripts.** The install runs with `--no-scripts`. When `composer.json` has a `post-install-cmd` or a `post-update-cmd` and the `setup` setting is empty, `info` says that they do not run (see [Prepare the project](#prepare-the-project)).
- **Composer plugins.** The install runs with `--no-scripts`, which skips the scripts of `composer.json` but not the plugins it allows. `phpstan/extension-installer`, for example, writes its configuration during the install.

`info` on a library that configures PHPUnit, PHPStan and PHP-CS-Fixer:

```
project       /tests/fixtures/library
php           8.2: lowest version allowed by require.php "^8.2"
image         php:8.2-cli
extensions    bcmath (composer.json or composer.lock), mbstring (composer.json or composer.lock)
dependencies  locked (composer.lock)
setup         none
services      none
checks        detected from configuration files
  composer-validate  composer.json
  test               phpunit.xml.dist
  commands           not configured (no commands setting)
  phpstan            phpstan.dist.neon
  phpcs              not configured (no .phpcs.xml, phpcs.xml, .phpcs.xml.dist, phpcs.xml.dist)
  ...
generators    applied by dagger generate, reported by dagger check as <name>/stale
  cs-fixer           .php-cs-fixer.dist.php
  rector             not configured (no rector.php, rector.dist.php)
  ...
```

## Settings

Settings go in `dagger.toml`, under `[modules.php.settings]`. The keys are the argument names of the module constructor, in camelCase.

```toml
[modules.php.settings]
version = "8.4"
extensions = ["pcov", "intl"]
phpstanConfig = "phpstan.ci.neon"
dependencies = "HIGHEST"
composerAuth = "env://COMPOSER_AUTH"
```

You can also set one from the command line:

```shell
dagger module settings php version 8.4
```

| Setting | Type | Default | Description |
| --- | --- | --- | --- |
| `path` | string | nearest `composer.json` | Directory of the project, relative to the workspace root |
| `version` | string | from `composer.json` and `composer.lock` | PHP minor version, such as `8.4` |
| `base` | container | `php:<version>-cli` | Container to start from. It must provide PHP. Its image decides the PHP version, so setting `version` too fails every check |
| `extensions` | list of strings | none | PHP extensions to install, on top of the `ext-*` requirements |
| `packages` | list of strings | none | System packages to install |
| `ini` | list of strings | none | php.ini directives, as `key=value`. `memory_limit=-1` is always set |
| `environment` | list of strings | none | Environment variables, as `KEY=VALUE`. An entry without `=` fails every check |
| `dependencies` | `LOCKED`, `LOWEST` or `HIGHEST` | `LOCKED` | `LOCKED`: `composer install`. `LOWEST`: `composer update --prefer-lowest --prefer-stable`. `HIGHEST`: `composer update --prefer-stable`. The case does not matter |
| `minimumStability` | `STABLE`, `RC`, `BETA`, `ALPHA` or `DEV` | the one of `composer.json` | Set with `composer config minimum-stability` before the install. Only with `LOWEST` or `HIGHEST`: with `LOCKED` every check fails |
| `installFlags` | list of strings | none | Extra flags for `composer install` or `composer update` |
| `globalPackages` | list of strings | none | Composer packages to install globally before the project, as `vendor/package`, optionally followed by a constraint after `:`, `=` or a space (`vendor/package:^2.0`). Their Composer plugins are allowed and apply to the project install. Their binaries run when the project does not have the tool |
| `setup` | list of strings | none | Shell commands to run in the project once it is installed, in order. See [Prepare the project](#prepare-the-project) |
| `commands` | list of strings | none | Shell commands of the `commands` check. See [Run the commands of your project](#run-the-commands-of-your-project) |
| `services` | list of services | none | Services that the checks, generators and functions reach by their hostname. Written in `dagger.toml` only: `dagger module settings` does not know a list of services. See [Services](#services) |
| `composerAuth` | secret | none | Value of `COMPOSER_AUTH`, for private packages |
| `tools` | list of strings | every tool with a configuration file | Checks and generators to run: `composer-validate`, `test`, `commands`, `phpstan`, `phpcs`, `mago-lint`, `mago-analyze`, `cs-fixer`, `rector`, `mago-format`. A listed one without its configuration file fails. A check not listed passes and a generator not listed changes nothing. An unknown name fails every check and generator |
| `exclude` | list of strings | none | Paths to leave out, on top of the defaults |
| `phpstanConfig` | string | detected | PHPStan configuration file, relative to the project, passed as `--configuration` |
| `csFixerConfig` | string | detected | PHP-CS-Fixer configuration file, passed as `--config` |
| `rectorConfig` | string | detected | Rector configuration file, passed as `--config` |
| `phpcsConfig` | string | detected | PHP_CodeSniffer ruleset, passed as `--standard` |
| `magoConfig` | string | detected | Mago configuration file, passed as `--config` |
| `phpunitArgs` | list of strings | none | Arguments of the `test` check, and of `phpunit` and `coverage` when they are called without `--args` |
| `phpstanArgs` | list of strings | none | Arguments added to every PHPStan run, including `phpstan-baseline` |
| `rectorArgs` | list of strings | none | Arguments added to every Rector run |
| `phpcsArgs` | list of strings | none | Arguments added to every PHP_CodeSniffer run |

A setting that is not a container, a directory or a secret can read an environment variable: `version = "env://PHP_VERSION"`. When the variable is not set, the default applies. A list takes its values separated by commas.

Dagger ignores a misspelled setting when it runs a check. `dagger workspace doctor` reports it.

`source` is a setting too, as `dagger module settings php` shows. It takes a directory, as a path or a `dag://` address, and exists for a calling module that passes the project as a directory (see [Use it from another module](#use-it-from-another-module)). In `dagger.toml`, set `path` instead: it tells the module where the project is in the workspace, which `info` shows and the generators need to write their changes in the right place.

### Prepare the project

An application often needs more than its dependencies before its tests or its linters can run: a warm cache, compiled assets. Composer scripts such as `post-install-cmd` do that on your machine, but the module installs with `--no-scripts`. List the commands in `setup`:

```toml
[modules.php.settings]
setup = [
  "php bin/console cache:clear",
  "php bin/console importmap:install",
]
```

They run in the project directory, one after the other, once the dependencies, the sources and the autoloader are in place. Every check, generator and function starts from the result, `container` included. A command that fails fails them all, with its output. Each command is a shell line, so `&&` and `$VARIABLE` work.

The commands run again when a file of the project changes, as they may read any of them.

### Services

Tests that need a database, or another server, take it from a module of your project:

```shell
dagger module install github.com/dagger/php-sdk@v1.9.0
dagger module init php --name services
```

Replace the generated class in `.dagger/modules/services/src/Services.php`. `withHostname()` gives the name under which your project reaches the service, and `withExposedPort()` lets Dagger wait until the service answers:

```php
<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\DaggerFunction;
use Dagger\Attribute\DaggerObject;
use Dagger\Service;

use function Dagger\core;

#[DaggerObject]
final class Services
{
    #[DaggerFunction]
    public function database(): Service
    {
        return core()->container()->from('postgres:17-alpine')
            ->withEnvVariable('POSTGRES_USER', 'app')
            ->withEnvVariable('POSTGRES_PASSWORD', 'app')
            ->withExposedPort(5432)
            ->asService(useEntrypoint: true)
            ->withHostname('database');
    }
}
```

Run `dagger generate`, then add the service to `dagger.toml`, with the variable your project reads:

```toml
[modules.php.settings]
environment = ["DATABASE_URL=postgresql://app:app@database:5432/app"]
services = ["dag://#Services.database"]
```

- A service starts empty. The `setup` commands do not reach it: their result is cached, so what they write to a database would be missing from the next run. Create the schema where the tests start, such as the PHPUnit bootstrap.
- The module that provides a service cannot take the container of `php` as well, as [your own checks](#add-your-own-checks) do: each would wait for the other, and Dagger stops with `recursive call detected`. Keep them in two modules.

### Private packages

Give Composer its credentials as a secret, never as plain text in `dagger.toml`.

```toml
[modules.php.settings]
composerAuth = "env://COMPOSER_AUTH"
```

```shell
export COMPOSER_AUTH='{"github-oauth":{"github.com":"..."}}'
dagger check
```

### A custom base image

`base` takes a container, so it can point at the output of another module. This is useful to add a database or system libraries the `packages` setting cannot provide. A `dag://#<Module>.<function>` address names a function of another module installed in the workspace. Here, `phpWithDb` of a module installed as `ci` returns the container:

```toml
[modules.php.settings]
base = "dag://#Ci.phpWithDb"
```

## Test against several dependency sets or PHP versions

Dagger environments overlay settings. This runs the checks against the lowest versions Composer allows.

```toml
[env.lowest.modules.php.settings]
dependencies = "LOWEST"
```

```shell
dagger check --env lowest
```

Dagger caches a check with no expiry, and the package registry is not one of its inputs. When Composer picks the versions, with `HIGHEST` or with `LOCKED` and no `composer.lock` (a library that ignores its lock), the module asks Composer at every run which versions it would install, with `composer update --no-install`. A release published since the last run changes the answer, and the install and the checks run again; the same answer keeps them cached. `LOWEST` picks the same versions at every run and asks nothing.

### A matrix from environment variables

When the rows differ in a few values, read them from the environment. Without the variables, the module uses its defaults, so `dagger check` keeps working on your machine.

```toml
[modules.php.settings]
version = "env://PHP_VERSION"
dependencies = "env://COMPOSER_DEPENDENCIES"
```

```shell
PHP_VERSION=8.5 COMPOSER_DEPENDENCIES=LOWEST dagger check
```

```yaml
jobs:
  check:
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        php: ['8.2', '8.3', '8.4', '8.5']
        dependencies: [LOWEST, HIGHEST]
    env:
      PHP_VERSION: ${{ matrix.php }}
      COMPOSER_DEPENDENCIES: ${{ matrix.dependencies }}
    steps:
      - uses: actions/checkout@v4
      - uses: dagger/dagger-for-github@v8.4.1
        with:
          version: v1.0.0
          verb: check
```

### A matrix of named environments

When the rows differ in many settings, or when you want to run one by its name, write one environment per row. The recipe below tests a Symfony bundle against several Symfony versions. `symfony/flex`, installed globally, reads `SYMFONY_REQUIRE` and keeps every Symfony package on that version during `composer update`. The bundle keeps its PHPStan configuration in `phpstan.dist.neon`, which the module finds by itself. `phpstan-6.4.dist.neon` includes it and ignores the errors that only Symfony 6.4 reports, so the `sf64` row names it with `phpstanConfig`. A row for a Symfony version without a stable release adds `minimumStability = "dev"`, as `sf81-dev` does.

```toml
[env.sf64.modules.php.settings]
version = "8.2"
dependencies = "HIGHEST"
globalPackages = ["symfony/flex"]
environment = ["SYMFONY_REQUIRE=6.4.*"]
phpstanConfig = "phpstan-6.4.dist.neon"

[env.sf74.modules.php.settings]
version = "8.4"
dependencies = "HIGHEST"
globalPackages = ["symfony/flex"]
environment = ["SYMFONY_REQUIRE=7.4.*"]

[env.sf80.modules.php.settings]
version = "8.4"
dependencies = "HIGHEST"
globalPackages = ["symfony/flex"]
environment = ["SYMFONY_REQUIRE=8.0.*"]

[env.sf81-dev.modules.php.settings]
version = "8.4"
dependencies = "HIGHEST"
minimumStability = "dev"
globalPackages = ["symfony/flex"]
environment = ["SYMFONY_REQUIRE=8.1.*"]
```

`HIGHEST` runs `composer update --prefer-stable`, so the `dev` row still takes stable releases where they exist. The module itself knows nothing about Symfony: `globalPackages`, `environment` and `phpstanConfig` are generic settings, and the versions come from the environment you write.

A GitHub Actions matrix runs one environment per job. Call the action once per job, and run any other Dagger command in a `run:` step: a second call of the action fails, because it runs `dagger --silent version` when the CLI is already installed, and the 1.0 CLI refuses that flag.

```yaml
jobs:
  check:
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        env: [sf64, sf74, sf80, sf81-dev]
    steps:
      - uses: actions/checkout@v4
      - uses: dagger/dagger-for-github@v8.4.1
        with:
          version: v1.0.0
          verb: check
          args: --env ${{ matrix.env }}
```

To run several PHP versions in one `dagger check`, install the module once per version, under different names, with a different `version` setting each.

```shell
dagger module install github.com/Neirda24/dagger-php-module/php@main --name php84
dagger module install github.com/Neirda24/dagger-php-module/php@main --name php85
dagger module settings php84 version 8.4
dagger module settings php85 version 8.5
```

## Several projects in one repository

The module checks one project per install. For a repository with several PHP projects, install it once per project, under different names, each with its own `path` setting.

```shell
dagger module install github.com/Neirda24/dagger-php-module/php@main --name api
dagger module install github.com/Neirda24/dagger-php-module/php@main --name worker
dagger module settings api path apps/api
dagger module settings worker path apps/worker
```

`dagger check` then runs `api/test`, `worker/test` and the other checks of each project, and `dagger api call api phpunit --args=...` runs some tests of one of them.

For a repository with many projects, such as a monorepo of components, install the module once and read the path from the environment. Each run covers one project.

```toml
[modules.php.settings]
path = "env://COMPONENT"
```

```shell
COMPONENT=src/Mailer dagger check
```

## Add your own checks

The [`commands` setting](#run-the-commands-of-your-project) covers most of what this module does not have. Write a module of your project when you want a check with its own name in `dagger check -l`, a generator, or another container. It takes the project container from this module, with PHP, the extensions and the dependencies installed.

```shell
dagger module install github.com/dagger/php-sdk@v1.9.0
dagger module init php --name ci
```

Replace the generated class in `.dagger/modules/ci/src/Ci.php`:

```php
<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\Check;
use Dagger\Attribute\DaggerFunction;
use Dagger\Attribute\DaggerObject;
use Dagger\Container;

#[DaggerObject]
final class Ci
{
    #[DaggerFunction]
    public function __construct(private readonly Container $php)
    {
    }

    #[DaggerFunction, Check]
    public function lintYaml(): void
    {
        $this->php->withExec(['php', 'bin/console', 'lint:yaml', 'config'])->sync();
    }
}
```

Regenerate the module, then wire the container:

```shell
dagger generate
dagger module settings ci php 'dag://#Php.container'
dagger check ci/lint-yaml
```

The container follows the settings of `dagger.toml` and the environment chosen with `--env`.

A library that ignores `composer.lock` in its `.gitignore` hides the one of the `ci` module too, and the second generation fails with `Cannot update only a partial set of packages without a lock file present`. Add `!/composer.lock` to `.dagger/modules/ci/.gitignore`. A later version of the PHP SDK does it for you.

## Use it from another module

A Dagger module can also call this module as a client, with its own arguments. The client does not read the settings of `dagger.toml` nor `--env`: to run on the project as it is configured, [wire the container](#add-your-own-checks) instead. From the directory of your module:

```shell
dagger module client add github.com/Neirda24/dagger-php-module/php@main
```

Then, in PHP:

```php
use Dagger\Clients\Php\Client as Php;

// The workspace argument must be passed explicitly.
$php = Php::php(ws: $ws, source: $dir);

// Use the container...
$php->container()->withExec(['php', '-v'])->sync();

// ...run the tests...
$php->phpunit(args: ['--testdox'])->sync();

// ...or run a check.
$check = Php::php(ws: $ws)->phpstan();
if (false === $check->pass()) {
    throw new RuntimeException($check->error()?->message() ?? 'phpstan failed');
}

// A generator has a stale check, and a changeset to read or apply.
$isClean = $php->csFixer()->stale()->pass();
$fixes = $php->csFixer()->changeset();
```

`pass()` returns a bool and `error()?->message()` the failure message. The settings of the module are named arguments of `Php::php()`. The PHP client cannot send a list of objects yet, so `services` takes IDs: `services: [$database->id()->getValue()]`.

## Performance

- The module reads `composer.json` and `composer.lock` once, when it loads. With `HIGHEST`, or with `LOCKED` and no `composer.lock`, it also runs `composer update --no-install` at every run, which takes about a second on a small project. Nothing else runs until a check or a function asks for a result.
- Dependencies install from the manifests alone, before the sources are copied. Editing a source file keeps the `composer install` layer cached. A project with a `path` repository is the exception: Composer needs those directories, so the whole project goes in before the install. The `globalPackages` layer comes before the manifests, so editing them keeps it cached too.
- `dagger check --since=main` and `dagger check --uncommitted` run only the checks that a change affects. The module reads one project, so a change outside it runs none of its checks, and a change to any file of the project runs them all. `exclude = ["docs", "*.md"]` keeps the documentation from counting.
- A CI job on a new engine pulls the images and compiles the extensions first, which takes about a minute with `intl` and `zip`. Put several commands in one job, as `run:` steps, or point `base` at an image that already has the extensions.
- The Composer cache is a Dagger cache volume, shared by every project. PHPStan has its own cache volume per project.
- The Composer package of Mago downloads the `mago` binary (about 11 MB) the first time it runs. When Mago can run, the build runs `mago --version` after the install and before the sources, with an autoloader of the dependencies alone, so the two Mago checks and the Mago generator share one download and editing a source file keeps it cached.
- A check or generator with no configuration file returns without running anything. It still starts the module's PHP process, which adds about 0.1 to 0.2 seconds next to the checks that run.
- `dagger.lock` pins the digest of the images the module pulls. Refresh the digests with `dagger lock update`.

## Limitations

- The official Debian-based `php` images are the default. Alpine images work through `base`, but are not tested.
- The install runs with `--no-scripts`, so `post-install-cmd` and `post-update-cmd` scripts do not run. Composer plugins still run. `composer dump-autoload --optimize` runs afterwards, with its `pre-autoload-dump` and `post-autoload-dump` scripts. An application that builds its cache or its assets in `post-install-cmd`, as Symfony applications do, lists those commands in the [`setup` setting](#prepare-the-project).
- Files that `.gitignore` excludes never enter the container, including assets that an earlier CI step built.
- Dagger runs Linux containers: keep another tool for the Windows and macOS rows of a matrix.
- A check with nothing to run passes, and a generator with nothing to run changes nothing. Use `info` and the `tools` setting to see and enforce what runs.
- `dagger generate` refuses two generators that change the same file: run them one at a time.
- There is no matrix setting: one run of `dagger check` is one row. See [the matrix recipes](#test-against-several-dependency-sets-or-php-versions).
- `composer audit` is a function, not a check.
- `setup` commands do not reach the services of the `services` setting.
- The Mago checks and generator need network access the first time they run, to download the binary from GitHub.

What the module waits for upstream, and how it uses each feature once it ships, is in [docs/architecture.md](docs/architecture.md).

## Development

The repository tests itself. `dagger.toml` installs the `php` module on `tests/fixtures/library`, and the `tests` module (`.dagger/modules/tests`) calls it through its generated client against the projects in `tests/fixtures`. A `lowest` environment runs the module's checks with `LOWEST` dependencies.

```shell
dagger check                            # the module's checks on the fixture, and the tests
dagger check tests                      # only the tests
dagger check --env lowest               # everything, with the lowest dependencies
dagger api call php info
dagger shell php/container
```

After a change to the constructor, a function signature or an attribute, run `dagger generate -y` before `dagger check`. A change inside a function body needs nothing. `dagger generate -y` also runs the module's generators on `tests/fixtures/library`, which leave it unchanged.

To try your checkout on a real project, install the module from its local path in that project:

```shell
cd path/to/your/app
dagger module install path/to/dagger-php-module/php
dagger check
```

The `source` in the project's `dagger.toml` then points at your checkout, so the next command uses every change you make to the module, with no commit or tag. Point it back at `github.com/Neirda24/dagger-php-module/php@<version>` when you are done.

## License

Apache-2.0. See [LICENSE](php/LICENSE).
