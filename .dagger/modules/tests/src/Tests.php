<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\Check;
use Dagger\Attribute\DaggerFunction;
use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;
use Dagger\CacheVolume;
use Dagger\Changeset;
use Dagger\Check as CheckResult;
use Dagger\Clients\Php\Client as PhpModule;
use Dagger\Clients\Php\Php;
use Dagger\Clients\Php\PhpDependencies;
use Dagger\Clients\Php\PhpStability;
use Dagger\Container;
use Dagger\Directory;
use Dagger\File;
use Dagger\Workspace;
use GraphQL\Exception\QueryError;
use RuntimeException;
use Throwable;

use function Dagger\core;
use function bin2hex;
use function implode;
use function in_array;
use function is_string;
use function json_decode;
use function json_encode;
use function random_bytes;
use function str_contains;
use function str_starts_with;
use function trim;
use function version_compare;

#[DaggerObject]
#[Doc('Tests of the php module, run against the fixtures in tests/fixtures')]
final class Tests
{
    // The message of a generator's stale check that has changes to apply.
    private const STALE = 'generated files are not up to date';

    private Workspace $ws;

    #[DaggerFunction]
    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
    }

    #[DaggerFunction, Check]
    #[Doc('The PHP version comes from the version setting, then from composer.json and composer.lock')]
    public function detectsPhpVersion(): void
    {
        $cases = [
            'library' => [PhpModule::php(ws: $this->ws, source: $this->fixture('library')), '8.2'],
            'minimal' => [PhpModule::php(ws: $this->ws, source: $this->fixture('minimal')), '8.3'],
            'version setting' => [PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), version: '8.5'), '8.5'],
            'exact patch' => [PhpModule::php(ws: $this->ws, source: self::project(['require' => ['php' => '8.3.10']])), '8.3'],
        ];

        foreach ($cases as $case => [$php, $expected]) {
            $actual = $php->phpVersion();
            if ($expected !== $actual) {
                throw new RuntimeException("{$case}: expected PHP {$expected}, got {$actual}");
            }
        }

        $unsupported = PhpModule::php(ws: $this->ws, source: self::project(['require' => ['php' => '^7.4']]));
        self::assertFails($unsupported->composerValidate(), 'No PHP version from 8.1 to 8.6 fits composer.json, which requires ^7.4', 'require.php ^7.4');
    }

    #[DaggerFunction, Check]
    #[Doc('Extensions that a locked package requires are installed')]
    public function installsLockedExtensions(): void
    {
        $lock = [
            'content-hash' => '',
            'packages' => [['name' => 'acme/images', 'version' => '1.0.0', 'type' => 'metapackage', 'require' => ['ext-gd' => '*']]],
            'packages-dev' => [],
        ];
        $php = PhpModule::php(ws: $this->ws, source: self::project(['name' => 'acme/app'], $lock));

        if (false === str_contains($php->info(), 'extensions         gd')) {
            throw new RuntimeException("info should list gd, it says:\n{$php->info()}");
        }

        $php->container()->withExec(['php', '-r', 'exit(extension_loaded("gd") ? 0 : 1);'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('mbstring is not built into every php image: php:8.6-cli lacks it, so it is installed')]
    public function installsMbstring(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: self::project(['name' => 'acme/app', 'require' => ['ext-mbstring' => '*']]), version: '8.6');

        $php->container()->withExec(['php', '-r', 'exit(extension_loaded("mbstring") ? 0 : 1);'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Packages from a path repository install')]
    public function installsPathRepositories(): void
    {
        $source = self::project([
            'name' => 'acme/app',
            'repositories' => [['type' => 'path', 'url' => 'packages/*']],
            'require' => ['acme/tool' => '*@dev'],
        ])->withNewFile('packages/tool/composer.json', json_encode(['name' => 'acme/tool', 'autoload' => ['psr-4' => ['Acme\\Tool\\' => 'src/']]]) ?: '');

        PhpModule::php(ws: $this->ws, source: $source)->container()->withExec(['test', '-d', 'vendor/acme/tool'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('On a library called from another module, composer-validate, test and phpstan pass and cs-fixer changes nothing')]
    public function libraryPasses(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('library'));

        self::assertPasses($php->composerValidate(), 'composer-validate');
        self::assertPasses($php->phpstan(), 'phpstan');
        self::assertPasses($php->csFixer()->stale(), 'cs-fixer');
        self::assertPasses($php->test(), 'test');
    }

    #[DaggerFunction, Check]
    #[Doc('A failing test fails the test check and the phpunit function, and the args of the function reach PHPUnit')]
    public function failingTestFails(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('failing'));

        self::assertFails($php->test(), 'FAILURES!', 'test');
        $php->phpunit(args: ['--filter', 'noTestHasThisName'])->sync();
        self::assertTestsFail($php, [], 'phpunit');
    }

    #[DaggerFunction, Check]
    #[Doc('The phpunitArgs setting gives the arguments of the test check and of phpunit called without args, and args replace them')]
    public function phpunitArgsAreTheDefault(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('failing'), phpunitArgs: ['--filter', 'noTestHasThisName']);

        self::assertPasses($php->test(), 'test with a filter that matches no test');
        $php->phpunit()->sync();
        self::assertTestsFail($php, ['--no-progress'], 'phpunit --no-progress, whatever phpunitArgs filters');
    }

    #[DaggerFunction, Check]
    #[Doc('The phpunitArgs setting runs the test check when no PHPUnit configuration file is at the root of the project')]
    public function phpunitArgsEnableTheTestCheck(): void
    {
        $failing = $this->fixture('failing');
        $source = $failing->withoutFile('phpunit.xml.dist')->withFile('ci.xml', $failing->file('phpunit.xml.dist'));

        $php = PhpModule::php(ws: $this->ws, source: $source, phpunitArgs: ['--configuration', 'ci.xml']);
        self::assertFails($php->test(), 'FAILURES!', 'test with --configuration ci.xml');

        if (false === str_contains($php->info(), 'test               phpunitArgs: --configuration ci.xml')) {
            throw new RuntimeException("info should give the arguments of the test check, it says:\n{$php->info()}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('coverage exports a report with pcov, and asks for an extension without it')]
    public function coverageNeedsAnExtension(): void
    {
        $clover = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), extensions: ['pcov'])->coverage()->file('clover.xml')->contents();
        if (false === str_contains($clover, 'Calculator.php')) {
            throw new RuntimeException("clover.xml should cover Calculator.php, it holds:\n{$clover}");
        }

        try {
            PhpModule::php(ws: $this->ws, source: $this->fixture('library'))->coverage()->sync();
        } catch (QueryError $error) {
            $stderr = $error->getErrorDetails()['extensions']['stderr'] ?? null;
            if (true === is_string($stderr) && true === str_contains($stderr, 'add one of them to the extensions setting')) {
                return;
            }

            throw $error;
        }

        throw new RuntimeException('coverage should fail without pcov nor xdebug, it passed');
    }

    #[DaggerFunction, Check]
    #[Doc('On clean code, PHP_CodeSniffer and Mago pass and the rector and mago-format generators change nothing')]
    public function qualityPasses(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('quality'));

        self::assertPasses($php->phpcs(), 'phpcs');
        self::assertPasses($php->magoLint(), 'mago-lint');
        self::assertPasses($php->magoAnalyze(), 'mago-analyze');
        self::assertPasses($php->rector()->stale(), 'rector');
        self::assertPasses($php->magoFormat()->stale(), 'mago-format');
    }

    #[DaggerFunction, Check]
    #[Doc('A violation fails the phpcs and Mago checks, and each generator changes the files it fixes')]
    public function qualityViolationsFail(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('failing'));

        self::assertFails($php->phpcs(), 'src/BadStyle.php', 'phpcs');
        self::assertFails($php->magoLint(), 'no-empty', 'mago-lint');
        self::assertFails($php->magoAnalyze(), 'invalid-return-statement', 'mago-analyze');
        self::assertFails($php->csFixer()->stale(), self::STALE, 'cs-fixer');
        self::assertFails($php->magoFormat()->stale(), self::STALE, 'mago-format');

        $modified = $php->rector()->changeset()->modifiedPaths();
        if (['src/DeadCode.php'] !== $modified) {
            throw new RuntimeException('rector should modify src/DeadCode.php only, it modified: ' . implode(', ', $modified));
        }
    }

    #[DaggerFunction, Check]
    #[Doc('rector.dist.php enables the rector generator when rector.php is missing')]
    public function detectsRectorDistConfig(): void
    {
        $failing = $this->fixture('failing');
        $source = $failing->withoutFile('rector.php')->withFile('rector.dist.php', $failing->file('rector.php'));

        $modified = PhpModule::php(ws: $this->ws, source: $source)->rector()->changeset()->modifiedPaths();
        if (['src/DeadCode.php'] !== $modified) {
            throw new RuntimeException('rector with rector.dist.php should modify src/DeadCode.php, it modified: ' . implode(', ', $modified));
        }
    }

    #[DaggerFunction, Check]
    #[Doc('A tool without configuration file is skipped: its check passes and its generator changes nothing')]
    public function skipsUnconfiguredTools(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'));

        self::assertPasses($php->composerValidate(), 'composer-validate');
        self::assertPasses($php->test(), 'test');
        self::assertPasses($php->commands(), 'commands');
        self::assertPasses($php->phpstan(), 'phpstan');
        self::assertPasses($php->phpcs(), 'phpcs');
        self::assertPasses($php->magoLint(), 'mago-lint');
        self::assertPasses($php->magoAnalyze(), 'mago-analyze');
        self::assertPasses($php->csFixer()->stale(), 'cs-fixer');
        self::assertPasses($php->rector()->stale(), 'rector');
        self::assertPasses($php->magoFormat()->stale(), 'mago-format');
        self::assertPasses($php->codegen()->stale(), 'codegen');
    }

    #[DaggerFunction, Check]
    #[Doc('composer-audit fails on a locked version with a security advisory, and passes on a project without dependencies')]
    public function auditsLockedVersions(): void
    {
        // A metapackage installs nothing, and Composer looks for its advisories by name and version.
        $lock = [
            'content-hash' => '',
            'packages' => [['name' => 'twig/twig', 'version' => '1.0.0', 'type' => 'metapackage']],
            'packages-dev' => [],
        ];
        $vulnerable = PhpModule::php(ws: $this->ws, source: self::project(['name' => 'acme/app', 'require' => ['twig/twig' => '1.0.0']], $lock));
        self::assertFails($vulnerable->composerAudit(ws: $this->ws), 'security vulnerability advisor', 'composer-audit');

        $minimal = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'));
        self::assertPasses($minimal->composerAudit(ws: $this->ws), 'composer-audit without dependencies');
    }

    #[DaggerFunction, Check]
    #[Doc('A generator run from above the project returns paths from there, and leaves alone the files that .gitignore excludes')]
    public function generatorsReturnPathsOfTheWorkspace(): void
    {
        $workspace = PhpModule::php(ws: $this->ws, path: './tests/fixtures/failing');
        $modified = $workspace->rector()->changeset()->modifiedPaths();
        if (['tests/fixtures/failing/src/DeadCode.php'] !== $modified) {
            throw new RuntimeException('rector should modify tests/fixtures/failing/src/DeadCode.php, it modified: ' . implode(', ', $modified));
        }

        $quality = $this->fixture('quality')->withNewFile('.gitignore', "/vendor/\n/src/Built.php\n");
        $built = PhpModule::php(ws: $this->ws, source: $quality, setup: ['printf "<?php\necho  1 ;" > src/Built.php']);
        self::assertPasses($built->magoFormat()->stale(), 'mago-format with a badly formatted file that .gitignore excludes');
    }

    #[DaggerFunction, Check]
    #[Doc('The args of a check or generator replace those of its setting')]
    public function callerArgsReplaceTheSetting(): void
    {
        $php = PhpModule::php(
            ws: $this->ws,
            source: $this->fixture('failing'),
            phpcsArgs: ['src/WrongType.php'],
            rectorArgs: ['src/WrongType.php'],
            csFixerArgs: ['--config=missing.php'],
        );

        self::assertPasses($php->phpcs(), 'phpcs on a clean file');
        self::assertFails($php->phpcs(args: ['src/BadStyle.php']), 'src/BadStyle.php', 'phpcs on a file with a violation');
        self::assertPasses($php->rector()->stale(), 'rector on a clean file');
        self::assertFails($php->rector(args: ['src/DeadCode.php'])->stale(), self::STALE, 'rector on a file with dead code');
        self::assertFails($php->csFixer()->stale(), 'missing.php', 'cs-fixer with a missing configuration file');
        self::assertFails($php->csFixer(args: ['src/BadStyle.php'])->stale(), self::STALE, 'cs-fixer on a file with a violation');
        self::assertPasses($php->magoAnalyze(args: ['src/BadStyle.php']), 'mago-analyze on a clean file');
    }

    #[DaggerFunction, Check]
    #[Doc('The args setting of a tool runs it when no default configuration file exists')]
    public function argsEnableEveryTool(): void
    {
        $failing = $this->fixture('failing');
        $source = $failing
            ->withoutFile('rector.php')
            ->withoutFile('phpcs.xml.dist')
            ->withoutFile('.php-cs-fixer.dist.php')
            ->withFile('rector-ci.php', $failing->file('rector.php'))
            ->withFile('phpcs-ci.xml', $failing->file('phpcs.xml.dist'))
            ->withFile('cs-fixer-ci.php', $failing->file('.php-cs-fixer.dist.php'));
        $php = PhpModule::php(
            ws: $this->ws,
            source: $source,
            phpcsArgs: ['--standard=phpcs-ci.xml'],
            csFixerArgs: ['--config=cs-fixer-ci.php'],
            rectorArgs: ['--config=rector-ci.php'],
        );

        self::assertFails($php->phpcs(), 'src/BadStyle.php', 'phpcs with phpcsArgs');
        self::assertFails($php->csFixer()->stale(), self::STALE, 'cs-fixer with csFixerArgs');
        self::assertFails($php->rector()->stale(), self::STALE, 'rector with rectorArgs');

        $library = $this->fixture('library')->withoutFile('phpstan.dist.neon')->withNewFile('broken.php', "<?php\n\nundefined_function();\n");
        $phpstan = PhpModule::php(ws: $this->ws, source: $library, phpstanArgs: ['--level=0', 'broken.php']);
        self::assertFails($phpstan->phpstan(), 'undefined_function', 'phpstan with phpstanArgs');

        $baseline = $phpstan->phpstanBaseline()->contents();
        if (false === str_contains($baseline, 'path: broken.php')) {
            throw new RuntimeException("The baseline should hold the error of broken.php, it holds:\n{$baseline}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('phpstan/extension-installer generates its configuration during the install')]
    public function runsComposerPlugins(): void
    {
        $source = self::project([
            'name' => 'acme/app',
            'require' => ['php' => '^8.2'],
            'require-dev' => ['phpstan/phpstan' => '^2.1', 'phpstan/extension-installer' => '^1.4', 'phpstan/phpstan-phpunit' => '^2.0'],
            'config' => ['allow-plugins' => ['phpstan/extension-installer' => true]],
        ]);
        $generated = PhpModule::php(ws: $this->ws, source: $source)->container()
            ->file('vendor/phpstan/extension-installer/src/GeneratedConfig.php')
            ->contents();

        if (false === str_contains($generated, 'phpstan/phpstan-phpunit')) {
            throw new RuntimeException("GeneratedConfig.php should list phpstan/phpstan-phpunit, it holds:\n{$generated}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('A global Composer plugin, given as name=constraint, applies to the install: symfony/flex with SYMFONY_REQUIRE pins symfony/console')]
    public function installsGlobalPackages(): void
    {
        $php = PhpModule::php(
            ws: $this->ws,
            source: self::project(['name' => 'acme/app', 'require' => ['php' => '^8.2', 'symfony/console' => '^6.4 || ^7.0']]),
            environment: ['SYMFONY_REQUIRE=6.4.*'],
            dependencies: PhpDependencies::HIGHEST,
            globalPackages: ['symfony/flex=^2.0'],
        );

        $installed = self::installedVersion($php, 'symfony/console');
        if (false === str_starts_with($installed, 'v6.4.')) {
            throw new RuntimeException("SYMFONY_REQUIRE=6.4.* should install symfony/console 6.4, it installed {$installed}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('A tool that the project does not require runs from globalPackages, and fails when it is nowhere')]
    public function runsGlobalTools(): void
    {
        $source = self::project(['name' => 'acme/app'])
            ->withFile('.php-cs-fixer.dist.php', $this->fixture('failing')->file('.php-cs-fixer.dist.php'))
            ->withDirectory('src', $this->fixture('failing')->directory('src'));

        $global = PhpModule::php(ws: $this->ws, source: $source, globalPackages: ['php-cs-fixer/shim']);
        self::assertFails($global->csFixer()->stale(), self::STALE, 'cs-fixer from globalPackages');

        $missing = PhpModule::php(ws: $this->ws, source: $source);
        self::assertFails($missing->csFixer()->stale(), '"php-cs-fixer": executable file not found', 'cs-fixer installed nowhere');
    }

    #[DaggerFunction, Check]
    #[Doc('The tool of the project runs before the one of the PATH')]
    public function prefersTheToolOfTheProject(): void
    {
        $base = core()->container()->from('php:8.4-cli')
            ->withNewFile('/usr/local/bin/phpstan', "#!/bin/sh\necho from the PATH >&2\nexit 1\n", permissions: 0o755);

        $library = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), base: $base);
        self::assertPasses($library->phpstan(), 'phpstan of the project');

        $source = $this->fixture('minimal')->withNewFile('phpstan.neon', '');
        self::assertFails(PhpModule::php(ws: $this->ws, source: $source, base: $base)->phpstan(), 'from the PATH', 'phpstan of the PATH');
    }

    #[DaggerFunction, Check]
    #[Doc('PHPStan runs on two checkouts of a project wait for each other, as they share one cache')]
    public function locksThePhpstanCache(): void
    {
        $base = self::fakePhpstan('flock --nonblock /tmp/phpstan/lock sleep 3 || { echo another run uses the cache >&2; exit 1; }');
        $baseline = fn (string $checkout): File => PhpModule::php(
            ws: $this->ws,
            source: self::project(['name' => 'acme/phpstan-lock'])->withNewFile('checkout.txt', $checkout),
            base: $base,
        )->phpstanBaseline();

        // The exec needs both files, so the engine makes them at the same time.
        core()->container()->from('alpine:3')
            ->withMountedFile('/first', $baseline('first'))
            ->withMountedFile('/second', $baseline('second'))
            ->withExec(['true'])
            ->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('PHPStan finds the cache of its last run, not the one of another environment, and no other tool mounts it')]
    public function keepsOnePhpstanCachePerEnvironment(): void
    {
        // Its baseline is what the last run on this cache left there.
        $base = self::fakePhpstan('touch /tmp/phpstan/name; cp /tmp/phpstan/name phpstan-baseline.neon; echo "$NAME" >/tmp/phpstan/name');
        $source = self::project(['name' => 'acme/phpstan-environments']);
        $last = fn (string $name, string $run): string => trim(PhpModule::php(
            ws: $this->ws,
            source: $source->withNewFile('run.txt', $run),
            base: $base,
            environment: ["NAME={$name}"],
        )->phpstanBaseline()->contents());

        $last('one', 'first');
        $other = $last('two', 'first');
        if ('one' === $other) {
            throw new RuntimeException('An environment should not find the PHPStan cache of another one');
        }

        $own = $last('one', 'second');
        if ('one' !== $own) {
            throw new RuntimeException("PHPStan should find the cache of its last run, it found \"{$own}\"");
        }

        PhpModule::php(ws: $this->ws, source: $source, base: $base)->container()->withExec(['test', '!', '-e', '/tmp/phpstan'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('PHP-CS-Fixer finds the cache of its last run, which is not one of its changes, and no other tool mounts it')]
    public function keepsTheCsFixerCache(): void
    {
        $base = self::fakeCsFixer();
        $source = self::project(['name' => 'acme/cs-fixer-cache'])->withNewFile('.php-cs-fixer.php', '');
        $fix = fn (string $run): Changeset => PhpModule::php(ws: $this->ws, source: $source->withNewFile('run.txt', $run), base: $base)
            ->csFixer()->changeset();

        $fix('first')->sync();
        $second = $fix('second');
        $last = $second->after()->file('last.txt')->contents();
        if ('first' !== $last) {
            throw new RuntimeException("PHP-CS-Fixer should find the cache of its last run, it found \"{$last}\"");
        }

        $added = $second->addedPaths();
        if (['last.txt'] !== $added) {
            throw new RuntimeException('The cache file should stay out of the changes, which add: ' . implode(', ', $added));
        }

        PhpModule::php(ws: $this->ws, source: $source, base: $base)->container()->withExec(['test', '!', '-e', '/tmp/php-cs-fixer'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('The cache function saves the caches in a directory that Git ignores, from which a tool starts when its volume is empty, and only then')]
    public function restoresTheSavedCaches(): void
    {
        $base = self::fakeCsFixer();
        $source = self::project(['name' => 'acme/saved-cache'])->withNewFile('.php-cs-fixer.php', '');
        // An environment that no run used has empty volumes, as a new engine does.
        $php = fn (string $environment, Directory $source): Php => PhpModule::php(ws: $this->ws, source: $source, base: $base, environment: ["NAME={$environment}"]);
        $last = static fn (string $environment, string $run, Directory $source): string => $php($environment, $source->withNewFile('run.txt', $run))
            ->csFixer()->changeset()->after()->file('last.txt')->contents();
        $volume = static fn (Directory $caches): string => trim($caches->glob('cs-fixer-*')[0] ?? throw new RuntimeException('The cache of PHP-CS-Fixer is not saved'), '/');

        [$used, $new] = [bin2hex(random_bytes(8)), bin2hex(random_bytes(8))];
        $last($used, 'first', $source);
        $saved = $php($used, $source)->cache($this->ws);
        if ("*\n" !== $saved->file('.gitignore')->contents()) {
            throw new RuntimeException('Git should ignore the saved caches');
        }

        $name = $volume($php($new, $source)->cache($this->ws));
        $restored = $source->withDirectory(".dagger-php-cache/{$name}", $saved->directory($volume($saved)));
        foreach (['second' => 'first', 'third' => 'second'] as $run => $expected) {
            $actual = $last($new, $run, $restored);
            if ($expected !== $actual) {
                throw new RuntimeException("The {$run} run should find the cache of the {$expected} one, it found \"{$actual}\"");
            }
        }

        $php($new, $restored)->container()->withExec(['test', '!', '-e', '.dagger-php-cache'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('A violation that cs-fixer/stale reports, and that nobody fixes, fails the next run too')]
    public function csFixerReportsAViolationAgain(): void
    {
        foreach (['first', 'second'] as $run) {
            $php = PhpModule::php(ws: $this->ws, source: $this->fixture('failing')->withNewFile('run.txt', $run));
            self::assertFails($php->csFixer()->stale(), self::STALE, "cs-fixer, {$run} run");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('minimumStability dev keeps stable versions with HIGHEST, passes composer-validate, and needs LOWEST or HIGHEST')]
    public function appliesMinimumStability(): void
    {
        $source = self::project(['name' => 'acme/app', 'description' => 'Test project', 'require' => ['php' => '^8.2', 'psr/log' => '^3.0']]);
        $php = PhpModule::php(ws: $this->ws, source: $source, dependencies: PhpDependencies::HIGHEST, minimumStability: PhpStability::DEV);

        $installed = self::installedVersion($php, 'psr/log');
        if (true === str_contains($installed, 'dev')) {
            throw new RuntimeException("HIGHEST should prefer a stable psr/log, it installed {$installed}");
        }

        $lock = json_decode($php->container()->file('composer.lock')->contents(), true);
        if ('dev' !== ($lock['minimum-stability'] ?? null)) {
            throw new RuntimeException('The install should run with minimum-stability dev, composer.lock says: ' . json_encode($lock['minimum-stability'] ?? null));
        }

        self::assertPasses($php->composerValidate(), 'composer-validate with minimumStability dev');

        $locked = PhpModule::php(ws: $this->ws, source: $source, minimumStability: PhpStability::DEV);
        self::assertFails($locked->composerValidate(), 'needs the dependencies setting LOWEST or HIGHEST', 'minimumStability with LOCKED');
    }

    #[DaggerFunction, Check]
    #[Doc('A project without composer.json fails composer-validate with a message naming the path setting')]
    public function missingComposerJsonFails(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: core()->directory());

        self::assertFails($php->composerValidate(), 'No composer.json', 'composer-validate');
    }

    #[DaggerFunction, Check]
    #[Doc('An exclude pattern that starts with ! takes back a directory left out by default, and nothing next to it')]
    public function excludeTakesAPathBack(): void
    {
        // The engine filters a project of the workspace and a source argument in two different ways.
        $exclude = ['!.dagger/modules/*/src'];
        $projects = [
            'the workspace' => PhpModule::php(ws: $this->ws, path: '.', version: '8.3', exclude: $exclude),
            'source' => PhpModule::php(ws: $this->ws, source: $this->ws->directory('/', include: ['.dagger']), version: '8.3', exclude: $exclude),
        ];

        foreach ($projects as $name => $php) {
            $kept = $php->container()->directory('.')->glob('.dagger/modules/tests/*');
            if (['.dagger/modules/tests/src/'] !== $kept) {
                throw new RuntimeException("{$name}: only .dagger/modules/tests/src should come back, the project holds: " . implode(', ', $kept));
            }
        }
    }

    #[DaggerFunction, Check]
    #[Doc('An exclude pattern that starts with ! does not take back what .gitignore excludes, even when Git tracks it')]
    public function excludeLeavesIgnoredPathsOut(): void
    {
        // Git tracks this file: the engine applies .gitignore to the files of the disk, not to those of withNewFile.
        $this->fixture('minimal')->file('var/ignored.txt')->sync();

        $kept = PhpModule::php(ws: $this->ws, path: 'tests/fixtures/minimal', exclude: ['!var'])->container()->directory('.')->glob('var/**');
        if ([] !== $kept) {
            throw new RuntimeException('var should stay out, the project holds: ' . implode(', ', $kept));
        }
    }

    #[DaggerFunction, Check]
    #[Doc('The LOWEST dependencies setting installs older versions than composer.lock')]
    public function installsLowestDependencies(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), dependencies: PhpDependencies::LOWEST);
        $installed = self::installedVersion($php, 'phpunit/phpunit');

        // composer.lock of the fixture holds 11.5.58; the lowest version without a security advisory is older.
        if (true !== version_compare($installed, '11.5.58', '<')) {
            throw new RuntimeException("LOWEST should install a phpunit/phpunit older than the locked 11.5.58, it installed {$installed}");
        }

        self::assertPasses($php->composerValidate(), 'composer-validate with LOWEST');
        self::assertPasses($php->phpstan(), 'phpstan with LOWEST');
        self::assertPasses($php->test(), 'test with LOWEST');
    }

    #[DaggerFunction, Check]
    #[Doc('HIGHEST, and LOCKED without composer.lock, install a release published since the last load, with no change in the project')]
    public function resolvesAtEachLoad(): void
    {
        $releases = core()->cacheVolume('dagger-php-tests-releases');
        $source = self::project([
            'name' => 'acme/app',
            'repositories' => [['type' => 'path', 'url' => '/releases/lib', 'options' => ['symlink' => false]]],
            'require' => ['acme/lib' => '^1.0'],
        ]);
        // A cache volume is not part of any cache key, as a package registry is not.
        $base = core()->container()->from('php:8.4-cli')->withMountedCache('/releases', $releases);

        self::publish($releases, '1.0.0');
        $first = PhpModule::php(ws: $this->ws, source: $source, base: $base, dependencies: PhpDependencies::HIGHEST);
        self::assertInstalled($first, 'acme/lib', '1.0.0', 'HIGHEST');

        self::publish($releases, '1.1.0');
        $second = PhpModule::php(ws: $this->ws, source: $source, base: $base, dependencies: PhpDependencies::HIGHEST, phpstanArgs: ['--memory-limit=1G']);
        self::assertInstalled($second, 'acme/lib', '1.1.0', 'HIGHEST after a release');

        self::publish($releases, '1.2.0');
        $unlocked = PhpModule::php(ws: $this->ws, source: $source, base: $base);
        self::assertInstalled($unlocked, 'acme/lib', '1.2.0', 'LOCKED without composer.lock after a release');
    }

    #[DaggerFunction, Check]
    #[Doc('The base setting decides the PHP version, whatever composer.json requires, and refuses the version setting')]
    public function baseDecidesThePhpVersion(): void
    {
        $base = core()->container()->from('php:8.4-cli');
        $source = self::project(['name' => 'acme/app', 'require' => ['php' => '>=8.7']]);

        $info = PhpModule::php(ws: $this->ws, source: $source, base: $base)->info();
        if (false === str_contains($info, 'php                the one of the base setting')) {
            throw new RuntimeException("info should leave the PHP version to the base setting, it says: {$info}");
        }

        $both = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), base: $base, version: '8.3');
        self::assertFails($both->composerValidate(), 'has no effect with the base setting', 'base with version');
    }

    #[DaggerFunction, Check]
    #[Doc('An entry of the environment setting without a value fails')]
    public function refusesEnvironmentWithoutValue(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), environment: ['APP_ENV']);

        self::assertFails($php->composerValidate(), 'expects KEY=VALUE, got "APP_ENV"', 'environment without a value');
    }

    #[DaggerFunction, Check]
    #[Doc('The setup commands run in order on the installed project, and one that fails fails the checks')]
    public function setupPreparesTheProject(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), setup: [
            'php -r "require \'vendor/autoload.php\'; echo \'one, two\';" > built.txt',
            'tr a-z A-Z < built.txt > copy.txt',
        ]);
        $copy = $php->container()->file('copy.txt')->contents();
        if ('ONE, TWO' !== $copy) {
            throw new RuntimeException("setup should have written \"ONE, TWO\" to copy.txt, it wrote \"{$copy}\"");
        }

        $broken = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), setup: ['echo no such cache >&2; exit 3']);
        self::assertFails($broken->composerValidate(), 'no such cache', 'composer-validate with a failing setup command');
    }

    #[DaggerFunction, Check]
    #[Doc('The commands check runs every command on the prepared project, and names all those that fail')]
    public function commandsReportEveryFailure(): void
    {
        $passing = PhpModule::php(
            ws: $this->ws,
            source: $this->fixture('minimal'),
            environment: ['EXPECTED=built'],
            setup: ['echo built > cache.txt'],
            commands: ['test "$(cat cache.txt)" = "$EXPECTED"', 'php -v'],
        );
        self::assertPasses($passing->commands(), 'commands');

        $failing = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), commands: ['exit 3', 'true', 'exit 4']);
        self::assertFails($failing->commands(), "2 of 3 commands failed:\n- exit 3 (exit code: 3", 'commands');
        self::assertFails($failing->commands(), "\n- exit 4 (exit code: 4", 'commands after a first failure');
    }

    #[DaggerFunction, Check]
    #[Doc('codegen returns the changes of all its commands, and none once their files are up to date')]
    public function codegenWritesFiles(): void
    {
        $source = $this->fixture('minimal')->withNewFile('docs/api.md', "one\n")->withNewFile('docs/removed.md', '');
        $commands = ['echo one > docs/api.md && echo two >> docs/api.md', 'rm -f docs/removed.md'];

        $stale = PhpModule::php(ws: $this->ws, source: $source, codegen: $commands)->codegen();
        self::assertFails($stale->stale(), self::STALE, 'codegen on files out of date');

        $after = $stale->changeset()->after();
        $page = $after->file('docs/api.md')->contents();
        if ("one\ntwo\n" !== $page || ['api.md'] !== $after->directory('docs')->entries()) {
            throw new RuntimeException("codegen should write \"one, two\" to docs/api.md and remove docs/removed.md, the page holds:\n{$page}");
        }

        $upToDate = PhpModule::php(ws: $this->ws, source: $after, codegen: $commands);
        self::assertPasses($upToDate->codegen()->stale(), 'codegen on files up to date');
    }

    #[DaggerFunction, Check]
    #[Doc('codegen fails when two of its commands change the same file, even with the same content, and names them')]
    public function codegenRefusesConflicts(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), codegen: ['touch other.md', 'echo one > api.md', 'echo one | tee api.md']);

        self::assertFails($php->codegen()->stale(), 'conflict between "echo one > api.md" and "echo one | tee api.md"', 'codegen with two commands on one file');
    }

    #[DaggerFunction, Check]
    #[Doc('codegen fails when one of its commands fails, whatever the others write')]
    public function codegenReportsAFailingCommand(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), codegen: ['touch written.txt', 'echo no such schema >&2; exit 3']);

        self::assertFails($php->codegen()->stale(), 'no such schema', 'codegen with a failing command');
    }

    #[DaggerFunction, Check]
    #[Doc('The project container reaches a service of the services setting by its hostname, and info names it')]
    public function reachesServices(): void
    {
        $web = core()->container()->from('php:8.4-cli')
            ->withNewFile('/www/index.html', 'from the service')
            ->withExposedPort(8000)
            ->asService(args: ['php', '-S', '0.0.0.0:8000', '-t', '/www'])
            ->withHostname('web');
        // The PHP client does not turn the objects of a list into their ID.
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), services: [$web->id()->getValue()]);

        $page = $php->container()->withExec(['php', '-r', 'echo file_get_contents("http://web:8000/");'])->stdout();
        if ('from the service' !== $page) {
            throw new RuntimeException("The container should read \"from the service\" on http://web:8000/, it read \"{$page}\"");
        }

        if (false === str_contains($php->info(), 'services           web')) {
            throw new RuntimeException("info should name the web service, it says:\n{$php->info()}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('info names the Composer scripts that the install skips, until the setup setting is set')]
    public function hintsAtSkippedScripts(): void
    {
        $source = self::project(['name' => 'acme/app', 'scripts' => ['post-install-cmd' => 'touch built.txt', 'cs' => 'php-cs-fixer fix']]);
        $hint = 'none, and the install skips post-install-cmd: put the commands your checks need in the setup setting';

        $info = PhpModule::php(ws: $this->ws, source: $source)->info();
        if (false === str_contains($info, $hint)) {
            throw new RuntimeException("info should say \"{$hint}\", it says:\n{$info}");
        }

        $set = PhpModule::php(ws: $this->ws, source: $source, setup: ['touch built.txt'])->info();
        if (false === str_contains($set, 'setup              touch built.txt') || true === str_contains($set, 'skips')) {
            throw new RuntimeException("info should list the setup command and no hint, it says:\n{$set}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('Building the container runs nothing: only a result asked for runs the commands')]
    public function buildIsLazy(): void
    {
        $broken = core()->container()->from('php:8.4-cli')->withExec(['false']);
        $container = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), base: $broken)->container();

        $container->id();

        try {
            $container->sync();
        } catch (Throwable) {
            return;
        }

        throw new RuntimeException('A container built on a failing base should fail once it runs');
    }

    /**
     * @param array<mixed>      $composer
     * @param array<mixed>|null $lock
     */
    private static function project(array $composer, ?array $lock = null): Directory
    {
        $project = core()->directory()->withNewFile('composer.json', json_encode($composer) ?: '{}');

        return null === $lock ? $project : $project->withNewFile('composer.lock', json_encode($lock) ?: '{}');
    }

    private function fixture(string $name): Directory
    {
        return $this->ws->directory("/tests/fixtures/{$name}");
    }

    private static function assertPasses(CheckResult $check, string $name): void
    {
        $failure = self::failure($check);
        if (null !== $failure) {
            throw new RuntimeException("{$name} should pass, it failed: {$failure}");
        }
    }

    private static function assertFails(CheckResult $check, string $expected, string $name): void
    {
        $failure = self::failure($check);
        if (null === $failure) {
            throw new RuntimeException("{$name} should fail, it passed");
        }

        if (false === str_contains($failure, $expected)) {
            throw new RuntimeException("{$name} should fail with \"{$expected}\", it failed with: {$failure}");
        }
    }

    /**
     * @param list<string> $args
     */
    private static function assertTestsFail(Php $php, array $args, string $name): void
    {
        try {
            $php->phpunit(args: $args)->sync();
        } catch (QueryError $error) {
            $stdout = $error->getErrorDetails()['extensions']['stdout'] ?? null;
            if (true === is_string($stdout) && true === str_contains($stdout, 'FAILURES!')) {
                return;
            }

            throw new RuntimeException("{$name}: PHPUnit itself should report the failure, the error is: " . json_encode($error->getErrorDetails()));
        }

        throw new RuntimeException("{$name} should fail on a failing test, it passed");
    }

    private static function fakePhpstan(string $script): Container
    {
        return core()->container()->from('php:8.4-cli')
            ->withNewFile('/usr/local/bin/phpstan', "#!/bin/sh\ntouch phpstan-baseline.neon\n{$script}\n", permissions: 0o755);
    }

    // Its only change is last.txt, what the last run left in the cache file.
    private static function fakeCsFixer(): Container
    {
        return core()->container()->from('php:8.4-cli')->withNewFile('/usr/local/bin/php-cs-fixer', <<<'SH'
            #!/bin/sh
            for arg in "$@"; do case "$arg" in --cache-file=*) cache="${arg#*=}" ;; esac; done
            touch "$cache"
            cp "$cache" last.txt
            cp run.txt "$cache"
            SH, permissions: 0o755);
    }

    private static function publish(CacheVolume $releases, string $version): void
    {
        core()->container()->from('alpine:3')
            ->withMountedCache('/releases', $releases)
            ->withEnvVariable('DAGGER_PHP_TESTS_RUN', bin2hex(random_bytes(8)))
            ->withNewFile('/composer.json', json_encode(['name' => 'acme/lib', 'version' => $version]) ?: '{}')
            ->withExec(['sh', '-c', 'mkdir -p /releases/lib && cp /composer.json /releases/lib/composer.json'])
            ->sync();
    }

    private static function assertInstalled(Php $php, string $package, string $expected, string $name): void
    {
        $installed = self::installedVersion($php, $package);
        if ($expected !== $installed) {
            throw new RuntimeException("{$name} should install {$package} {$expected}, it installed {$installed}");
        }
    }

    private static function installedVersion(Php $php, string $package): string
    {
        $show = json_decode($php->container()->withExec(['composer', 'show', $package, '--format=json'])->stdout(), true);

        return $show['versions'][0] ?? throw new RuntimeException("composer show {$package} gave no version");
    }

    // The message of a failed check, followed by the output of the command that failed.
    private static function failure(CheckResult $check): ?string
    {
        try {
            if (true === $check->pass()) {
                return null;
            }

            $error = $check->error();
            if (null === $error) {
                return 'no error message';
            }

            $output = [$error->message()];
            foreach ($error->values() as $value) {
                $value = (array) $value;
                if (true === in_array($value['Name'] ?? null, ['stdout', 'stderr'], true)) {
                    $output[] = (string) json_decode((string) $value['Value'], true);
                }
            }

            return implode("\n", $output);
        } catch (Throwable $error) {
            return $error->getMessage();
        }
    }
}
