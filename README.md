# PHP

A Dagger module that runs the toolchain of any PHP project. It reads `composer.json` and `composer.lock` to pick the PHP version and the extensions, installs the dependencies, and runs each tool the project configures: PHPUnit, PHPStan, PHP_CodeSniffer, Mago, PHP-CS-Fixer and Rector. `dagger check` runs everything, `dagger generate` applies the fixes, and each tool also runs alone, with the arguments you give it.

## Install

You need the [Dagger CLI](https://docs.dagger.io/install) v1.0.0 or later, and a container runtime such as Docker. From the root of your project:

```shell
dagger module install github.com/Neirda24/dagger-php-module/php@main
```

Commit the `dagger.toml` and `dagger.lock` it writes. No version is tagged yet: pin one when there is. A project that still has the `dagger.json` of Dagger 0.x runs `dagger workspace migrate` first.

## Use it

```shell
dagger api call php info                                    # what the module found, and what each check will run
dagger check                                                # every check
dagger check php/test php/phpstan                           # some of them
dagger check --since=main                                   # the checks that your changes affect
dagger generate                                             # apply the fixes, after a preview
dagger api call php phpstan --args=src/Mailer               # one tool, with your arguments
dagger api call php phpunit --args=--filter,Mailer stdout   # some tests
dagger shell php/container                                  # a shell in the project, with PHP and its dependencies
```

Start with `info` when a tool does not run as you expect.

| Check | Runs | When it finds | Default arguments |
| --- | --- | --- | --- |
| `php/composer-validate` | `composer validate --no-check-publish` | Always. It fails without a `composer.json` | |
| `php/composer-audit` | `composer audit --locked`, again at every run | A package in `composer.json` | |
| `php/test` | The `phpunit` function | `phpunit.xml`, `phpunit.dist.xml` or `phpunit.xml.dist` | `phpunitArgs` |
| `php/phpstan` | `phpstan analyse --no-progress` | `phpstan.neon`, `phpstan.neon.dist` or `phpstan.dist.neon`, with or without a leading dot | `phpstanArgs` |
| `php/phpcs` | `phpcs -q` | `.phpcs.xml`, `phpcs.xml`, `.phpcs.xml.dist` or `phpcs.xml.dist` | `phpcsArgs` |
| `php/mago-lint`, `php/mago-analyze` | `mago lint`, `mago analyze` | `mago.toml`, or another name Mago reads | |
| `php/commands` | [The commands of your project](#your-own-commands) | The `commands` setting | |

| Generator | Runs | When it finds | Default arguments |
| --- | --- | --- | --- |
| `php/cs-fixer` | `php-cs-fixer fix` | `.php-cs-fixer.php` or `.php-cs-fixer.dist.php` | `csFixerArgs` |
| `php/rector` | `rector process --no-progress-bar` | `rector.php` or `rector.dist.php` | `rectorArgs` |
| `php/mago-format` | `mago format` | `mago.toml`, or another name Mago reads | |
| `php/codegen` | [The commands of your project that write files](#commands-that-write-files) | The `codegen` setting | |

`dagger check` also runs each generator, as `php/cs-fixer/stale` for example: it fails while there are fixes to apply, and shows them as a patch. `dagger check --generated=false` leaves those out.

A tool runs when its configuration file is at the root of the project, or when its default arguments are set. Otherwise its check passes without running anything, as Dagger has no "skipped" status, and its generator changes nothing.

The binary is the one of the project's `vendor/bin`, then of `globalPackages`, then of the image. A configured tool found nowhere fails with `executable file not found`.

### Arguments

The default arguments of a tool are a setting of your project, in `dagger.toml`:

```toml
[modules.php.settings]
phpunitArgs = ["--testsuite", "unit"]
phpstanArgs = ["--configuration=phpstan.ci.neon", "--memory-limit=1G"]
```

`dagger check` uses them. Called by hand, every tool takes `--args`, which replaces them:

```shell
dagger api call php phpunit --args=--testsuite,integration stdout
dagger api call php phpcs --args=--report=summary
dagger api call php rector --args=src/Mailer changeset              # preview, then apply
```

`--args` splits its value on commas. An argument that holds one goes between double quotes: `--args='"--filter=/a{1,2}/"'`.

`phpunit` returns its container, so you can also read a file it writes when the tests pass: `phpunit --args=--log-junit,/tmp/junit.xml file --path=/tmp/junit.xml export --path=junit.xml`.

### Leave a check out

```toml
[modules.php.check]
skip = ["composer-audit"]

[modules.php.generate]
skip = ["cs-fixer"]          # and its stale check
```

Dagger ignores a name that matches nothing: `dagger check -l` shows what remains.

### Reports

```shell
dagger api call php coverage export --path=coverage                            # HTML and clover.xml, with pcov or xdebug in extensions
dagger api call php phpstan-baseline export --path=phpstan-baseline.neon       # the current errors
```

`coverage` exports nothing when a test fails. To get the reports in that case too, see [PHPUnit reports](#phpunit-reports).

## Prepare the project

An application often needs more than its dependencies: a warm cache, compiled assets, a database. The install skips the scripts of `composer.json` (`--no-scripts`), and `info` names those your project declares. List the commands your checks need in `setup`:

```toml
[modules.php.settings]
extensions = ["intl"]
environment = ["APP_ENV=test"]
setup = [
  "php bin/console cache:clear",
  "php bin/console importmap:install",
]
```

Each command is a shell line. They run in order on the installed project, and every check, generator and function starts from the result. They run again when a file of the project changes.

### Private packages

```toml
[modules.php.settings]
composerAuth = "env://COMPOSER_AUTH"
```

```shell
export COMPOSER_AUTH='{"github-oauth":{"github.com":"..."}}'
```

### Services

Tests that need a database, or another server, take it from a module of your project:

```shell
dagger module install github.com/dagger/php-sdk@v1.9.0
dagger module init php --name services
```

```php
// .dagger/modules/services/src/Services.php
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

Run `dagger generate`, then name the service in `dagger.toml`:

```toml
[modules.php.settings]
environment = ["DATABASE_URL=postgresql://app:app@database:5432/app"]
services = ["dag://#Services.database"]
```

A service starts empty, and the `setup` commands do not reach it: their result is cached, so what they write to a database would be missing from the next run. Create the schema where the tests start, such as the PHPUnit bootstrap.

## Your own commands

The linters of your framework, another test runner or a script need no code:

```toml
[modules.php.settings]
commands = [
  "php bin/console lint:yaml config --parse-tags",
  "php bin/console lint:container",
  "pest",
]
```

The `php/commands` check runs them all, each from the same container, and names every one that fails. To run one by hand: `dagger shell php/container -c 'php bin/console lint:container'`.

### Commands that write files

A command that writes files to commit, such as a generated documentation or a fixer the module does not run, goes in `codegen`:

```toml
[modules.php.settings]
codegen = [
  "php docs/generate.php",
  "php bin/generate-models && php-cs-fixer fix --using-cache=no src/Model",
]
```

The entries run in parallel, each from the same container. Within an entry, `&&` runs commands in order and stops at the first that fails. `dagger generate php/codegen` applies what they all changed. `dagger check` runs `php/codegen/stale`, which fails with the patch while a file is out of date.

- Two entries that change the same file fail the generator, even when they write the same content: the error names the file and both entries. Join them with `&&`.
- When an entry fails, so does the generator, and `dagger generate` applies nothing, not even the fixes of the other generators. Leave a command that only checks in `commands`. `phpcbf` exits with 1 after a fix in PHP_CodeSniffer 3, not in 4.
- When `cs-fixer`, `rector` or `mago-format` also covers the files an entry writes, end the entry with the same tool on those files, as above. Otherwise each generator undoes the other.
- Every file they write counts, except in `vendor` and where a `.gitignore` of the project excludes it. One above the project does not count: a cache that only it excludes shows as a change at every run.
- Keep the files they write out of `exclude`: the container does not have them, so they show as new at every run.
- Do not write the same files in `setup`: the generator starts from its result, and finds nothing to change.

### A module of your project

When you want a check or a generator with its own name, or another container, write a module of your project. It receives the project container, with the settings of `dagger.toml` and of `--env`:

```shell
dagger module init php --name ci
```

```php
// .dagger/modules/ci/src/Ci.php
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

```shell
dagger generate
dagger module settings ci php 'dag://#Php.container'
dagger check ci/lint-yaml
```

- Keep it apart from the module that provides your `services`: each would wait for the other, and Dagger stops with `recursive call detected`.
- A library that ignores `composer.lock` in its `.gitignore` hides the one of this module too, and the next `dagger generate` fails with `Cannot update only a partial set of packages`. Add `!/composer.lock` to `.dagger/modules/ci/.gitignore`.

## Continuous integration

```yaml
jobs:
  check:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: dagger/dagger-for-github@v8.4.1
        with:
          version: v1.0.0
          verb: check
```

Call the action once per job, and run any other Dagger command in a `run:` step: a second call fails with the 1.0 CLI.

### PHPUnit reports

A failed test stops a Dagger call before it exports anything. A Dagger script goes on: this job shows the tests in the testdox format, uploads the JUnit, clover and HTML reports whatever the result, and fails with the exit code of PHPUnit. It needs `extensions = ["pcov"]` in the settings, and a `<source>` in the PHPUnit configuration for the coverage.

```yaml
jobs:
  phpunit:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: dagger/dagger-for-github@v8.4.1
        with:
          version: v1.0.0
          dagger-flags: --progress report
          shell: |
            run=$(php | container | with-exec --expect ANY -- phpunit --testdox --colors=always --testdox-text /reports/testdox.txt --log-junit /reports/junit.xml --coverage-html /reports/html --coverage-clover /reports/clover.xml)
            $run | stdout
            $run | directory /reports | export reports
            .exit $($run | exit-code)
      - name: Show the tests in the job summary
        if: ${{ !cancelled() }}
        run: |
          { echo '```'; cat reports/testdox.txt; echo '```'; } >> "$GITHUB_STEP_SUMMARY"
      - uses: actions/upload-artifact@v4
        if: ${{ !cancelled() }}
        with:
          name: phpunit
          path: reports
```

- PHPUnit runs once: the last three lines of the script read its result.
- The script calls PHPUnit itself, so `phpunitArgs` does not apply: add your arguments to its command. It cannot hold a single quote, which the action does not escape.
- `dagger check` runs the tests too. In a job next to this one, leave them out with `args: --skip php/test`.
- On your machine, save the script to a file and run `dagger <file>`.

### Caches between jobs

A new engine, in CI or after a reset of Docker, has no cache of PHPStan and PHP-CS-Fixer. The `cache` function saves both in the project, from its root:

```shell
dagger api call php cache -o .dagger-php-cache
```

The tools start from this directory when the engine has no cache, and leave it alone otherwise. They never write to it: run the command again to update it. It holds its own `.gitignore`, and the module leaves it out of the project.

On GitHub Actions:

```yaml
    steps:
      - uses: actions/checkout@v4
      - uses: actions/cache/restore@v4
        with:
          path: .dagger-php-cache
          key: dagger-php-${{ github.run_id }}
          restore-keys: dagger-php-
      - uses: dagger/dagger-for-github@v8.4.1
        with:
          version: v1.0.0
          verb: check
      - if: ${{ !cancelled() }}
        run: dagger api call php cache -o .dagger-php-cache
      - uses: actions/cache/save@v4
        if: ${{ !cancelled() }}
        with:
          path: .dagger-php-cache
          key: dagger-php-${{ github.run_id }}
```

On GitLab CI, in a job that can already run Dagger:

```yaml
check:
  cache:
    key: dagger-php
    paths: [.dagger-php-cache]
    when: always
  script:
    - dagger check
  after_script:
    - dagger api call php cache -o .dagger-php-cache
```

In a [matrix](#matrix), add the name of the environment to the key, and `--env` to the command.

### Matrix

An environment overlays the settings. One row of the matrix is one environment, which you can also run on your machine with `dagger check --env sf64`. Here, a Symfony bundle is tested on two versions of Symfony: `symfony/flex`, installed globally, reads `SYMFONY_REQUIRE` and keeps every Symfony package on that version.

```toml
[modules.php.settings]
dependencies = "HIGHEST"
globalPackages = ["symfony/flex"]

[env.lowest.modules.php.settings]
dependencies = "LOWEST"

[env.sf64.modules.php.settings]
version = "8.2"
environment = ["SYMFONY_REQUIRE=6.4.*"]
phpstanArgs = ["--configuration=phpstan-6.4.dist.neon"]

[env.sf81-dev.modules.php.settings]
version = "8.4"
minimumStability = "dev"
environment = ["SYMFONY_REQUIRE=8.1.*"]
```

```yaml
    strategy:
      fail-fast: false
      matrix:
        env: [lowest, sf64, sf81-dev]
    steps:
      - uses: actions/checkout@v4
      - uses: dagger/dagger-for-github@v8.4.1
        with:
          version: v1.0.0
          verb: check
          args: --env ${{ matrix.env }}
```

When the rows differ in one or two values, read them from the environment instead: `version = "env://PHP_VERSION"`, then `PHP_VERSION=8.5 dagger check`. Without the variable, the default applies.

### Several projects

The module checks one project per install. Install it once per project, under different names:

```shell
dagger module install github.com/Neirda24/dagger-php-module/php@main --name api
dagger module settings api path apps/api
```

In a repository with many components, install it once with `path = "env://COMPONENT"`, then run `COMPONENT=src/Mailer dagger check`.

## Settings

They go in `dagger.toml`, under `[modules.php.settings]`. `dagger workspace doctor` reports a misspelled one, which Dagger otherwise ignores.

| Setting | Default | Description |
| --- | --- | --- |
| `path` | nearest `composer.json` | Directory of the project, relative to the workspace root |
| `version` | from `composer.json` and `composer.lock` | PHP minor version, such as `8.4`. By default `config.platform.php`, or the lowest version from 8.1 to 8.6 that `require.php` and the locked packages allow |
| `base` | `php:<version>-cli` | Container to start from. It brings its own PHP, so it excludes `version`. `dag://#Ci.base` takes the one a module returns |
| `extensions` | none | PHP extensions, on top of the `ext-*` that `composer.json` and `composer.lock` require |
| `packages` | none | System packages, on top of `git` and `unzip` |
| `ini` | none | php.ini directives, as `key=value`, on top of `memory_limit=-1` |
| `environment` | none | Environment variables, as `KEY=VALUE` |
| `dependencies` | `LOCKED` | `LOCKED` runs `composer install`, `HIGHEST` `composer update`, `LOWEST` `composer update --prefer-lowest` |
| `minimumStability` | the one of `composer.json` | `STABLE`, `RC`, `BETA`, `ALPHA` or `DEV`, with `LOWEST` or `HIGHEST` only |
| `installFlags` | none | Extra flags for `composer install` or `composer update` |
| `composerAuth` | none | Secret for [private packages](#private-packages) |
| `globalPackages` | none | Composer packages to install globally before the project, such as `vendor/package:^2.0`. Their plugins apply to the install, and their binaries are in the `PATH`. Dagger keeps the version it installed until the setting changes |
| `exclude` | none | Paths to leave out, on top of `vendor`, `.dagger`, `.git`, `node_modules` and what `.gitignore` excludes, even when Git tracks it. A pattern that starts with `!` [takes a path back](#good-to-know) |
| `setup` | none | Shell commands that [prepare the project](#prepare-the-project) |
| `services` | none | [Services](#services) the project reaches by their hostname. Written by hand: `dagger module settings` does not show lists of services |
| `commands` | none | Shell commands of the [`commands` check](#your-own-commands) |
| `codegen` | none | Shell commands [that write files to commit](#commands-that-write-files) |
| `phpunitArgs`, `phpstanArgs`, `phpcsArgs`, `csFixerArgs`, `rectorArgs` | none | [Default arguments](#arguments) of each tool |

## Use it from another module

`dagger module client add github.com/Neirda24/dagger-php-module/php@main`, from the directory of your module, generates a client. It takes the settings as named arguments, and ignores those of `dagger.toml`.

```php
use Dagger\Clients\Php\Client as Php;

$php = Php::php(ws: $ws, source: $dir, phpstanArgs: ['--level=max', 'src']);

$php->container()->withExec(['php', '-v'])->sync();
$php->phpunit(args: ['--testdox'])->sync();
$php->phpstan()->pass();                        // bool; error()?->message() says why
$php->csFixer()->changeset();                   // or stale()->pass()
```

The PHP client cannot send a list of objects yet: `services` takes IDs, `[$database->id()->getValue()]`.

## Good to know

- **Cache.** A check runs again when a file or a setting of the project changes: `exclude = ["docs", "*.md"]` keeps the documentation from counting. The dependencies install before the sources arrive, so editing a source file does not reinstall them.
- **PHPStan cache.** `phpstan` and `phpstan-baseline` keep PHPStan's result cache from one run to the next, one for each `version`, `dependencies`, `minimumStability`, `environment` and `phpstanArgs`. Two runs on the same cache, such as two checkouts of the project, wait for each other. PHPStan run from `commands` or `container` starts without it.
- **PHP-CS-Fixer cache.** `cs-fixer` keeps its cache in the same way, with `csFixerArgs` instead of `phpstanArgs`, so it skips the files it already knows to be clean. A new version of PHP or PHP-CS-Fixer, or other rules, empties it, but not a change to the code of a custom fixer: turn it off with `->setUsingCache(false)` in the configuration file, or `--using-cache=no` in `csFixerArgs`.
- **Caches outside Docker.** The engine holds both caches, so they go with it. [Save them](#caches-between-jobs) in the project to find them again after a reset of Docker.
- **Your Dagger modules.** The tools do not see `.dagger`. When the configuration of one of them covers your own modules, as the finder of PHP-CS-Fixer can, take their sources back with `exclude = ["!.dagger/modules/*/src"]`, or `["!.dagger/src"]` for a module migrated from Dagger 0.x. What `.gitignore` excludes stays out, such as the `vendor` of a module: PHPStan does not find the classes of Dagger there.
- **New releases.** With `HIGHEST`, `LOWEST`, or no `composer.lock`, the module asks Composer at every run which versions it would install, and installs again when the answer changes.
- **Cold start.** A CI job on a new engine pulls the images and compiles the extensions, about a minute with `intl` and `zip`. Put several commands in one job, or point `base` at an image that has the extensions.
- **Generators.** Run them from the root of the project, or above: Dagger applies no change above the current directory, so from elsewhere a generator that has changes to apply fails and says where to go. When two of them change the same file, `dagger generate` refuses to merge: run one at a time.
- **Git.** Composer installs without `.git`, even when `exclude` takes it back, so it cannot guess the version of the project. When a requirement needs it, add `COMPOSER_ROOT_VERSION=8.3.x-dev` to `environment`.
- **Path repositories.** Composer finds the ones inside the project, not those above it.
- **Images.** The Debian-based `php` images are the default. Alpine works through `base`, but is not tested. Dagger runs Linux containers only.

## Development

`dagger.toml` installs the module on `tests/fixtures/library`, and the module in `.dagger/modules/tests` calls it against the other fixtures.

```shell
dagger check
dagger generate dagger-php-sdk/generate -y     # after a change to a signature or an attribute
```

To try your checkout on a real project, run `dagger module install path/to/dagger-php-module/php` there. What the module waits for upstream is in [docs/architecture.md](docs/architecture.md).

## License

MIT. See [LICENSE](LICENSE). The code generated in the `sdk` directories is under Apache-2.0, the license of the Dagger SDK.
