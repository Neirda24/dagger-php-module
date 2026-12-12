# PHP

The PHP module runs Composer, PHPUnit, PHPStan and PHP-CS-Fixer on any PHP project. It reads `composer.json` and `composer.lock` to pick the PHP version and the extensions, installs the dependencies, and runs a check for every tool whose configuration file it finds.

## Requirements

The module needs the Dagger CLI v1.0.0-beta.31 or later. Dagger 1.0 is in beta: the `latest` install channel still serves 0.21.x, which cannot load this module.

```shell
curl -fsSL https://dl.dagger.io/dagger/install.sh | DAGGER_VERSION=v1.0.0-beta.31 sh
```

## Add it to your workspace

```shell
dagger module install github.com/Neirda24/dagger-php-module/php@main
```

No version is tagged yet, so the examples use `@main`. Releases will be tagged, and you should pin one when they are.

## Quick start

Run these commands from the root of your project, next to `composer.json`.

```shell
dagger api call php info          # what the module found and what each check will run
dagger check -l                   # list the checks
dagger check                      # run every check
dagger check -i                   # run the checks, open an interactive shell where one fails
```

`info` runs no tool. Start with it when a check does not do what you expect.

## Checks

| Check | Runs | Runs when |
| --- | --- | --- |
| `php/composer-validate` | `composer validate --no-check-publish` | A `composer.json` exists. Without one the check fails and names the `path` setting |
| `php/phpunit` | `vendor/bin/phpunit` | `phpunit.xml`, `phpunit.xml.dist` or `phpunit.dist.xml` exists |
| `php/phpstan` | `vendor/bin/phpstan analyse --no-progress` | `phpstan.neon`, `phpstan.neon.dist` or `phpstan.dist.neon` exists |
| `php/cs-fixer` | `vendor/bin/php-cs-fixer fix --dry-run --diff` | `.php-cs-fixer.php` or `.php-cs-fixer.dist.php` exists |

```shell
dagger check php/phpunit          # one check
dagger check 'php/*stan'          # a pattern
```

A tool whose configuration file is missing is skipped, and its check passes: Dagger has no "skipped" status. Use `info` to see what runs, and the `tools` setting to require tools (see [Settings](#settings)).

A configured tool whose binary is not installed fails with a message naming the Composer package to add to `require-dev`.

## Functions

These are not checks. They run on demand.

| Command | What it does |
| --- | --- |
| `dagger api call php info` | Prints what the module detected and what each check will run |
| `dagger api call php container terminal` | Opens a shell in the project container, with PHP, the extensions and the dependencies installed |
| `dagger api call php cs-fixer-fix` | Fixes the code style, prints the diff and asks before writing it to the workspace |
| `dagger api call php coverage export --path=coverage` | Runs PHPUnit with coverage and exports the HTML report and `clover.xml`. Needs `pcov` or `xdebug` in `extensions` |
| `dagger api call php phpstan-baseline export --path=phpstan-baseline.neon` | Generates a PHPStan baseline of the current errors |
| `dagger api call php composer-audit stdout` | Runs `composer audit --locked` |

`composer audit` is a function and not a check on purpose: Dagger caches a function result with no expiry, so a check would keep reporting the advisories of the day it first ran. Run it on a schedule that changes its inputs, or call it from your own pipeline.

Checks take no arguments: the `phpunitArgs` and `phpstanArgs` settings pass extra arguments to PHPUnit and PHPStan. `coverage` also takes `--args` for a single run.

## What the module detects

- **Project directory.** The `path` setting, relative to the workspace root. Empty: the directory of the nearest `composer.json` above the current directory, or the workspace root if there is none.
- **PHP version.** The `version` setting. Otherwise `config.platform.php` of `composer.json`, then the lowest minor version, from 8.1 to 8.6, that `require.php` and the `php` requirement of every package in `composer.lock` allow (the lock counts only when `dependencies` is `LOCKED`). With no requirement at all, 8.5. When no version from 8.1 to 8.6 fits, every check fails and asks for the `version` setting.
- **Extensions.** Every `ext-*` of `require` and `require-dev`, and of the packages in `composer.lock`, plus the `extensions` setting, installed with [mlocati/php-extension-installer](https://github.com/mlocati/docker-php-extension-installer). Extensions that every official image already has are not installed.
- **Image.** `php:<version>-cli`, unless the `base` setting gives another container. `git` and `unzip` are always installed, plus the `packages` setting.
- **Excluded paths.** `vendor`, `.dagger`, `.git` and `node_modules` never enter the container, nor, when the project is read from the workspace, the files `.gitignore` excludes. The `exclude` setting adds more.
- **Binaries.** Tools run from `config.bin-dir` of `composer.json`, `vendor/bin` by default.

## Settings

Settings go in `dagger.toml`, under `[modules.php.settings]`. The keys are the argument names of the module constructor, in camelCase.

```toml
[modules.php.settings]
version = "8.4"
extensions = ["pcov", "intl"]
phpunitArgs = ["--testdox"]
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
| `base` | container | `php:<version>-cli` | Container to start from. It must provide PHP |
| `extensions` | list of strings | none | PHP extensions to install, on top of the `ext-*` requirements |
| `packages` | list of strings | none | System packages to install |
| `ini` | list of strings | none | php.ini directives, as `key=value`. `memory_limit=-1` is always set |
| `environment` | list of strings | none | Environment variables, as `KEY=VALUE` |
| `dependencies` | enum | `LOCKED` | `LOCKED`: `composer install`. `LOWEST`: `composer update --prefer-lowest --prefer-stable`. `HIGHEST`: `composer update` |
| `installFlags` | list of strings | none | Extra flags for `composer install` or `composer update` |
| `composerAuth` | secret | none | Value of `COMPOSER_AUTH`, for private packages |
| `tools` | list of strings | every tool with a configuration file | Checks to run: `composer-validate`, `phpunit`, `phpstan`, `cs-fixer`. A listed check without its configuration file fails, a check not listed is skipped, an unknown name fails every check |
| `exclude` | list of strings | none | Paths to leave out, on top of the defaults |
| `phpunitArgs` | list of strings | none | Arguments added to every PHPUnit run, including `coverage` |
| `phpstanArgs` | list of strings | none | Arguments added to every PHPStan run, including `phpstan-baseline` |

`source` is not a setting: it lets a calling module pass the project as a directory (see [Use it from another module](#use-it-from-another-module)).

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

`base` takes a container, so it can point at the output of another module. This is useful to add a database or system libraries the `packages` setting cannot provide.

```toml
[modules.php.settings]
base = "dag://ci/php-with-db"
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

There is no built-in matrix setting. To test several PHP versions, install the module once per version, under different names, with a different `version` setting each.

```shell
dagger module install github.com/Neirda24/dagger-php-module/php@main --name php84
dagger module install github.com/Neirda24/dagger-php-module/php@main --name php85
dagger module settings php84 version 8.4
dagger module settings php85 version 8.5
```

## Use it from another module

A Dagger module can call this module as a client. From the directory of your module:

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

// ...or run a check.
$check = Php::php(ws: $ws)->phpunit();
if (false === $check->pass()) {
    throw new RuntimeException($check->error()?->message() ?? 'phpunit failed');
}
```

`pass()` returns a bool and `error()?->message()` the failure message. The settings of the module are named arguments of `Php::php()`.

## Performance

- The module reads `composer.json` and `composer.lock` once, when it loads. Nothing else runs until a check or a function asks for a result.
- Dependencies install from the manifests alone, before the sources are copied. Editing a source file keeps the `composer install` layer cached. A project with a `path` repository is the exception: Composer needs those directories, so the whole project goes in before the install.
- The Composer cache is a Dagger cache volume, shared by every project. PHPStan has its own cache volume per project.
- `dagger.lock` pins the digest of the images the module pulls. Refresh the digests with `dagger lock update`.

## Limitations

- The official Debian-based `php` images are the default. Alpine images work through `base`, but are not tested.
- The install runs with `--no-scripts`, so `post-install-cmd` and `post-update-cmd` scripts do not run. `composer dump-autoload --optimize` runs afterwards, with its `pre-autoload-dump` and `post-autoload-dump` scripts.
- A check with nothing to run passes. Use `info` and the `tools` setting to see and enforce what runs.
- There is no matrix setting. See the section above.
- `composer audit` is a function, not a check.

## Development

The repository tests itself. `dagger.toml` installs the `php` module on `tests/fixtures/library`, and the `tests` module (`.dagger/modules/tests`) calls it through its generated client against the projects in `tests/fixtures`.

```shell
dagger check                            # the module's checks on the fixture, and the tests
dagger check tests                      # only the tests
dagger api call php info
dagger api call php container terminal
```

After a change to the constructor, a function signature or an attribute, run `dagger generate -y` before `dagger check`. A change inside a function body needs nothing.

To try your checkout on a real project, install the module from its local path in that project:

```shell
cd path/to/your/app
dagger module install path/to/dagger-php-module/php
dagger check
```

The `source` in the project's `dagger.toml` then points at your checkout, so the next command uses every change you make to the module, with no commit or tag. Point it back at `github.com/Neirda24/dagger-php-module/php@<version>` when you are done.

## License

Apache-2.0. See [LICENSE](php/LICENSE).
