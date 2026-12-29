<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\Check;
use Dagger\Attribute\DaggerFunction;
use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;
use Dagger\CacheVolume;
use Dagger\Check as CheckResult;
use Dagger\Clients\Php\Client as PhpModule;
use Dagger\Clients\Php\Php;
use Dagger\Clients\Php\PhpDependencies;
use Dagger\Clients\Php\PhpStability;
use Dagger\Directory;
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
        self::assertFails($unsupported->composerValidate(), 'No PHP version from 8.1 to 8.6 satisfies', 'require.php ^7.4');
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

        if (false === str_contains($php->info(), 'gd (composer.json or composer.lock)')) {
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
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), tools: ['composer-validate', 'test', 'phpstan', 'cs-fixer']);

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

        $php = PhpModule::php(ws: $this->ws, source: $source, tools: ['test'], phpunitArgs: ['--configuration', 'ci.xml']);
        self::assertFails($php->test(), 'FAILURES!', 'test with --configuration ci.xml');

        if (false === str_contains($php->info(), 'test               phpunit --configuration ci.xml')) {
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
    }

    #[DaggerFunction, Check]
    #[Doc('info names a tool that composer.json requires and no configuration file enables, and so does a tools setting that lists it')]
    public function hintsAtUnconfiguredTools(): void
    {
        $source = self::project(['name' => 'acme/app', 'require-dev' => ['phpstan/phpstan' => '^2.1', 'carthage-software/mago' => '^1.0']]);

        $info = PhpModule::php(ws: $this->ws, source: $source)->info();
        foreach (
            [
                'not configured (no phpstan.neon, phpstan.neon.dist, phpstan.dist.neon): phpstan/phpstan is required, add a configuration file to run it',
                'carthage-software/mago is required, add a configuration file to run it',
            ] as $hint
        ) {
            if (false === str_contains($info, $hint)) {
                throw new RuntimeException("info should say \"{$hint}\", it says:\n{$info}");
            }
        }

        $strict = PhpModule::php(ws: $this->ws, source: $source, tools: ['phpstan']);
        self::assertFails($strict->phpstan(), 'none was found. phpstan/phpstan is required, add a configuration file to run it.', 'phpstan listed in tools');

        $minimal = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'))->info();
        if (true === str_contains($minimal, 'is required')) {
            throw new RuntimeException("info of minimal should hint at no tool, it says:\n{$minimal}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('A check or generator listed in the tools setting fails when its configuration file is missing, one left out does nothing, an unknown name fails')]
    public function toolsSettingIsStrict(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), tools: ['phpstan', 'test', 'commands']);
        self::assertFails($php->phpstan(), 'phpstan needs', 'phpstan');
        self::assertFails($php->test(), 'test needs phpunit.xml', 'test');
        self::assertFails($php->commands(), 'commands needs a commands setting', 'commands');

        $phpcs = PhpModule::php(ws: $this->ws, source: $this->fixture('failing'), tools: ['phpcs'], commands: ['false']);
        self::assertPasses($phpcs->test(), 'test left out of tools');
        self::assertPasses($phpcs->commands(), 'commands left out of tools');
        self::assertPasses($phpcs->csFixer()->stale(), 'cs-fixer left out of tools');
        self::assertPasses($phpcs->rector()->stale(), 'rector left out of tools');
        self::assertPasses($phpcs->magoFormat()->stale(), 'mago-format left out of tools');

        $rector = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), tools: ['rector', 'mago-format']);
        self::assertFails($rector->rector()->stale(), 'rector needs rector.php', 'rector');
        self::assertFails($rector->magoFormat()->stale(), 'mago-format needs mago.toml', 'mago-format');
        self::assertPasses($rector->magoLint(), 'mago-lint');

        $typo = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), tools: ['php-stan']);
        self::assertFails($typo->composerValidate(), 'Unknown tools setting: php-stan', 'composer-validate with a typo in tools');
    }

    #[DaggerFunction, Check]
    #[Doc('The phpstanConfig setting picks the configuration file, even when no default one exists')]
    public function configSettingPicksTheFile(): void
    {
        $alt = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), tools: ['phpstan'], phpstanConfig: 'phpstan-alt.dist.neon');
        self::assertPasses($alt->phpstan(), 'phpstan with phpstan-alt.dist.neon');
        if (false === str_contains($alt->info(), 'phpstan            phpstan-alt.dist.neon (phpstanConfig setting)')) {
            throw new RuntimeException("info should name phpstan-alt.dist.neon, it says:\n{$alt->info()}");
        }

        $missing = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), phpstanConfig: 'missing.neon');
        self::assertFails($missing->phpstan(), 'missing.neon', 'phpstan with a missing configuration file');

        $source = $this->fixture('library')
            ->withoutFile('phpstan.dist.neon')
            ->withNewFile('ci.neon', "parameters:\n    level: 0\n    paths:\n        - broken.php\n")
            ->withNewFile('broken.php', "<?php\n\nundefined_function();\n");
        $ci = PhpModule::php(ws: $this->ws, source: $source, tools: ['phpstan'], phpstanConfig: 'ci.neon');
        self::assertFails($ci->phpstan(), 'undefined_function', 'phpstan with ci.neon and no default configuration');
    }

    #[DaggerFunction, Check]
    #[Doc('The csFixerConfig, rectorConfig, phpcsConfig and magoConfig settings reach their tools')]
    public function configSettingsReachEveryTool(): void
    {
        $failing = $this->fixture('failing');
        $source = $failing
            ->withoutFile('rector.php')
            ->withoutFile('phpcs.xml.dist')
            ->withoutFile('mago.toml')
            ->withFile('rector-ci.php', $failing->file('rector.php'))
            ->withFile('phpcs-ci.xml', $failing->file('phpcs.xml.dist'))
            ->withFile('mago-ci.toml', $failing->file('mago.toml'));
        $php = PhpModule::php(ws: $this->ws, source: $source, rectorConfig: 'rector-ci.php', phpcsConfig: 'phpcs-ci.xml', magoConfig: 'mago-ci.toml');

        self::assertFails($php->rector()->stale(), self::STALE, 'rector with rectorConfig');
        self::assertFails($php->phpcs(), 'src/BadStyle.php', 'phpcs with phpcsConfig');
        self::assertFails($php->magoAnalyze(), 'invalid-return-statement', 'mago-analyze with magoConfig');

        $csFixer = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), csFixerConfig: 'missing-cs.php');
        self::assertFails($csFixer->csFixer()->stale(), 'missing-cs.php', 'cs-fixer with a missing csFixerConfig');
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
    #[Doc('A tool that the project does not require runs from globalPackages, and fails with the package to add when it is nowhere')]
    public function runsGlobalTools(): void
    {
        $source = self::project(['name' => 'acme/app'])
            ->withFile('.php-cs-fixer.dist.php', $this->fixture('failing')->file('.php-cs-fixer.dist.php'))
            ->withDirectory('src', $this->fixture('failing')->directory('src'));

        $global = PhpModule::php(ws: $this->ws, source: $source, globalPackages: ['php-cs-fixer/shim']);
        self::assertFails($global->csFixer()->stale(), self::STALE, 'cs-fixer from globalPackages');

        $missing = PhpModule::php(ws: $this->ws, source: $source);
        self::assertFails($missing->csFixer()->stale(), 'require friendsofphp/php-cs-fixer in require-dev or in the globalPackages setting', 'cs-fixer installed nowhere');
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
    #[Doc('The LOWEST dependencies setting installs older versions than composer.lock')]
    public function installsLowestDependencies(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), dependencies: PhpDependencies::LOWEST);
        $installed = self::installedVersion($php, 'phpunit/phpunit');

        // composer.lock of the fixture holds 11.5.58; the lowest version without a security advisory is older.
        if (true !== version_compare($installed, '11.5.58', '<')) {
            throw new RuntimeException("LOWEST should install a phpunit/phpunit older than the locked 11.5.58, it installed {$installed}");
        }

        $php->phpunit()->sync();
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
        if (false === str_contains($info, 'php           the one of the base setting')) {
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

        if (false === str_contains($php->info(), 'services      web')) {
            throw new RuntimeException("info should name the web service, it says:\n{$php->info()}");
        }
    }

    #[DaggerFunction, Check]
    #[Doc('info names the Composer scripts that the install skips, until the setup setting is set')]
    public function hintsAtSkippedScripts(): void
    {
        $source = self::project(['name' => 'acme/app', 'scripts' => ['post-install-cmd' => 'touch built.txt', 'cs' => 'php-cs-fixer fix']]);
        $hint = 'none (the install skips post-install-cmd: put the commands your checks need in the setup setting)';

        $info = PhpModule::php(ws: $this->ws, source: $source)->info();
        if (false === str_contains($info, $hint)) {
            throw new RuntimeException("info should say \"{$hint}\", it says:\n{$info}");
        }

        $set = PhpModule::php(ws: $this->ws, source: $source, setup: ['touch built.txt'])->info();
        if (false === str_contains($set, 'setup         touch built.txt') || true === str_contains($set, 'skips')) {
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
