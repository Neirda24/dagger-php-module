<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\Check;
use Dagger\Attribute\DaggerFunction;
use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;
use Dagger\Attribute\Generate;
use Dagger\Attribute\ListOfType;
use Dagger\Changeset;
use Dagger\Container;
use Dagger\Directory;
use Dagger\File;
use Dagger\Secret;
use Dagger\Service;
use Dagger\Workspace;
use GraphQL\Exception\QueryError;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pad;
use function array_unique;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function escapeshellarg;
use function explode;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function ltrim;
use function md5;
use function preg_split;
use function random_bytes;
use function rtrim;
use function sort;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use function Dagger\core;

#[DaggerObject]
#[Doc('PHP toolchain: Composer, PHPUnit, PHPStan, PHP_CodeSniffer and Mago checks, and PHP-CS-Fixer, Rector and Mago format generators, configured from composer.json')]
final class Php
{
    private const COMPOSER_IMAGE = 'composer:2';
    private const EXTENSION_INSTALLER_IMAGE = 'mlocati/php-extension-installer:2';
    private const WORKDIR = '/app';
    private const INI_DIR = '/etc/dagger-php';
    private const COMPOSER_HOME = '/composer';
    private const RESOLUTION_VARIABLE = 'DAGGER_PHP_RESOLUTION';
    private const TOOLS = ['composer-validate', 'test', 'commands', 'phpstan', 'cs-fixer', 'rector', 'phpcs', 'mago-lint', 'mago-analyze', 'mago-format'];
    private const DEFAULT_EXCLUDE = ['vendor', '.dagger', '**/.git', '**/node_modules'];
    private const PHPUNIT_CONFIGS = ['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'];
    private const PHPSTAN_CONFIGS = ['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'];
    private const CS_FIXER_CONFIGS = ['.php-cs-fixer.php', '.php-cs-fixer.dist.php'];
    private const RECTOR_CONFIGS = ['rector.php', 'rector.dist.php'];
    private const PHPCS_CONFIGS = ['.phpcs.xml', 'phpcs.xml', '.phpcs.xml.dist', 'phpcs.xml.dist'];
    private const MAGO_CONFIGS = ['mago.toml', 'mago.yaml', 'mago.yml', 'mago.json', 'mago.dist.toml', 'mago.dist.yaml', 'mago.dist.yml', 'mago.dist.json'];
    private const MAGO_PACKAGE = 'carthage-software/mago';
    private const MAGO_CHECKS = ['mago-lint', 'mago-analyze', 'mago-format'];
    // Runs the mago wrapper once with a vendor-only autoloader, as the root autoload paths come with the sources.
    private const MAGO_WARMUP = <<<'SH'
        set -e
        test -x "$1" || exit 0
        php -r '$c = json_decode(file_get_contents("composer.json")); unset($c->autoload, $c->{"autoload-dev"}); file_put_contents("/tmp/dagger-php-mago.json", json_encode($c));'
        COMPOSER=/tmp/dagger-php-mago.json composer dump-autoload --no-scripts --no-plugins
        rm /tmp/dagger-php-mago.json
        exec "$1" --version
        SH;
    // Runs a tool of the project, or the one of the PATH, where globalPackages puts its own.
    private const TOOL_RUNNER = <<<'SH'
        bin=$1 missing=$2
        shift 2
        test -x "$bin" || bin=$(command -v "${bin##*/}") || { echo "$missing" >&2; exit 1; }
        exec "$bin" "$@"
        SH;
    private const TOOL_PACKAGES = [
        'test' => ['phpunit/phpunit'],
        'phpstan' => ['phpstan/phpstan'],
        'cs-fixer' => ['friendsofphp/php-cs-fixer', 'php-cs-fixer/shim'],
        'rector' => ['rector/rector'],
        'phpcs' => ['squizlabs/php_codesniffer'],
        'mago-lint' => [self::MAGO_PACKAGE],
        'mago-analyze' => [self::MAGO_PACKAGE],
        'mago-format' => [self::MAGO_PACKAGE],
    ];

    #[DaggerFunction]
    #[Doc('PHP minor version the project runs on. Empty with the base setting, which brings its own')]
    public string $phpVersion;

    private string $versionReason;

    // Workspace path of the project; empty when the project comes from the source argument.
    private string $root;

    private string $projectName;

    // Workspace directory the CLI was run from, where it applies a returned Changeset.
    private string $cwd = '/';

    private string $binDir = 'vendor/bin';

    private string $vendorDir = 'vendor';

    private bool $hasComposerJson = false;

    private bool $hasComposerLock = false;

    private string $phpunitConfig = '';

    private string $phpstanConfig = '';

    private string $csFixerConfig = '';

    private string $rectorConfig = '';

    private string $phpcsConfig = '';

    private string $magoConfig = '';

    /** @var list<string> the config settings that are set, such as phpstanConfig */
    #[ListOfType('string')]
    private array $configSettings = [];

    /** @var list<string> tool packages that composer.json requires directly */
    #[ListOfType('string')]
    private array $requiredToolPackages = [];

    /** @var list<string> */
    #[ListOfType('string')]
    private array $composerExtensions = [];

    /** @var list<string> */
    #[ListOfType('string')]
    private array $settingExtensions = [];

    /** @var list<string> */
    #[ListOfType('string')]
    private array $tools;

    /** @var list<string> */
    #[ListOfType('string')]
    private array $phpunitArgs;

    /** @var list<string> */
    #[ListOfType('string')]
    private array $phpstanArgs;

    /** @var list<string> */
    #[ListOfType('string')]
    private array $rectorArgs;

    /** @var list<string> */
    #[ListOfType('string')]
    private array $phpcsArgs;

    /** @var list<string> */
    #[ListOfType('string')]
    private array $setup;

    /** @var list<string> */
    #[ListOfType('string')]
    private array $commands;

    /** @var list<string> hostnames of the services setting */
    #[ListOfType('string')]
    private array $serviceNames = [];

    /** @var list<string> scripts of composer.json that --no-scripts skips */
    #[ListOfType('string')]
    private array $skippedScripts = [];

    private Dependencies $dependencies;

    private bool $customBase;

    private Container $env;

    /**
     * @param list<string> $extensions
     * @param list<string> $packages
     * @param list<string> $ini
     * @param list<string> $environment
     * @param list<string> $installFlags
     * @param list<string> $tools
     * @param list<string> $exclude
     * @param list<string> $phpstanArgs
     * @param list<string> $rectorArgs
     * @param list<string> $phpcsArgs
     * @param list<string> $globalPackages
     * @param list<string> $setup
     * @param list<Service> $services
     * @param list<string> $phpunitArgs
     * @param list<string> $commands
     */
    #[DaggerFunction]
    public function __construct(
        #[Doc('The workspace, filled in by Dagger')]
        Workspace $ws,
        #[Doc('Project directory to use instead of reading it from the workspace')]
        ?Directory $source = null,
        #[Doc('Directory of the project, relative to the workspace root. Empty: the nearest composer.json above the current directory')]
        string $path = '',
        #[Doc('PHP minor version, such as 8.4. Empty: the lowest version composer.json and composer.lock allow')]
        string $version = '',
        #[Doc('Container to start from instead of the official php image. It must provide PHP, and excludes the version setting')]
        ?Container $base = null,
        #[ListOfType('string')]
        #[Doc('PHP extensions to install, on top of the ext-* requirements of composer.json')]
        array $extensions = [],
        #[ListOfType('string')]
        #[Doc('System packages to install')]
        array $packages = [],
        #[ListOfType('string')]
        #[Doc('php.ini directives, as key=value')]
        array $ini = [],
        #[ListOfType('string')]
        #[Doc('Environment variables, as KEY=VALUE')]
        array $environment = [],
        #[Doc('How Composer installs the dependencies: LOCKED runs composer install, LOWEST composer update --prefer-lowest --prefer-stable, HIGHEST composer update --prefer-stable')]
        Dependencies $dependencies = Dependencies::Locked,
        #[ListOfType('string')]
        #[Doc('Extra flags for composer install or composer update')]
        array $installFlags = [],
        #[Doc('Value of COMPOSER_AUTH, for private packages')]
        ?Secret $composerAuth = null,
        #[ListOfType('string')]
        #[Doc('Checks and generators to run: composer-validate, test, commands, phpstan, phpcs, mago-lint, mago-analyze, cs-fixer, rector, mago-format. Empty: every one whose configuration file is found. A listed one without its configuration fails')]
        array $tools = [],
        #[ListOfType('string')]
        #[Doc('Paths to leave out of the project, on top of vendor, .dagger, .git and node_modules')]
        array $exclude = [],
        #[ListOfType('string')]
        #[Doc('Arguments added to every PHPStan run')]
        array $phpstanArgs = [],
        #[ListOfType('string')]
        #[Doc('Arguments added to every Rector run')]
        array $rectorArgs = [],
        #[ListOfType('string')]
        #[Doc('Arguments added to every PHP_CodeSniffer run')]
        array $phpcsArgs = [],
        #[Doc('PHPStan configuration file, relative to the project. Empty: phpstan.neon, phpstan.neon.dist or phpstan.dist.neon')]
        string $phpstanConfig = '',
        #[Doc('PHP-CS-Fixer configuration file, relative to the project. Empty: .php-cs-fixer.php or .php-cs-fixer.dist.php')]
        string $csFixerConfig = '',
        #[Doc('Rector configuration file, relative to the project. Empty: rector.php or rector.dist.php')]
        string $rectorConfig = '',
        #[Doc('PHP_CodeSniffer ruleset, relative to the project. Empty: .phpcs.xml, phpcs.xml, .phpcs.xml.dist or phpcs.xml.dist')]
        string $phpcsConfig = '',
        #[Doc('Mago configuration file, relative to the project. Empty: mago.toml or another name Mago reads')]
        string $magoConfig = '',
        #[ListOfType('string')]
        #[Doc('Composer packages to install globally before the project, as vendor/package, optionally followed by a constraint after :, = or a space. Their plugins are allowed')]
        array $globalPackages = [],
        #[Doc('minimum-stability for LOWEST and HIGHEST. Empty: the one of composer.json')]
        ?Stability $minimumStability = null,
        #[ListOfType('string')]
        #[Doc('Shell commands to run in the project once it is installed, such as the build of a cache or of assets')]
        array $setup = [],
        #[ListOfType(Service::class)]
        #[Doc('Services that the checks, generators and functions reach by their hostname, such as a database')]
        array $services = [],
        #[ListOfType('string')]
        #[Doc('Arguments of the test check, and of the phpunit and coverage functions when they are called without any')]
        array $phpunitArgs = [],
        #[ListOfType('string')]
        #[Doc('Shell commands of the commands check, such as the linters of a framework')]
        array $commands = [],
    ) {
        $this->root = null === $source ? self::resolveRoot($ws, $path) : '';
        $this->cwd = null === $source ? '/' . trim($ws->cwd(), '/') : '/';
        if (null !== $minimumStability && Dependencies::Locked === $dependencies) {
            throw new InvalidArgumentException('The minimumStability setting needs the dependencies setting LOWEST or HIGHEST: with LOCKED, composer.lock decides the versions.');
        }

        if (null !== $base && '' !== $version) {
            throw new InvalidArgumentException("The version setting ({$version}) has no effect with the base setting, whose image decides the PHP version. Remove one of them.");
        }

        $this->dependencies = $dependencies;
        $this->customBase = null !== $base;
        $this->settingExtensions = ComposerProject::installable($extensions);
        $this->tools = self::knownTools($tools);
        $this->phpunitArgs = $phpunitArgs;
        $this->phpstanArgs = $phpstanArgs;
        $this->rectorArgs = $rectorArgs;
        $this->phpcsArgs = $phpcsArgs;
        $this->setup = $setup;
        $this->commands = $commands;

        $excluded = array_merge(self::DEFAULT_EXCLUDE, $exclude);
        $project = null === $source
            ? $ws->directory($this->root, exclude: $excluded, gitignore: true)
            : $source->filter(exclude: $excluded);

        $configs = [
            'phpstanConfig' => $phpstanConfig,
            'csFixerConfig' => $csFixerConfig,
            'rectorConfig' => $rectorConfig,
            'phpcsConfig' => $phpcsConfig,
            'magoConfig' => $magoConfig,
        ];
        [$project, $manifests, $pathRepositories] = $this->detect($project, $version, $configs);
        $this->env = $this->build(
            $project,
            $manifests,
            $pathRepositories,
            $base,
            $packages,
            $ini,
            $environment,
            $composerAuth,
            $installFlags,
            $globalPackages,
            $minimumStability,
        );
        foreach ($setup as $command) {
            $this->env = $this->env->withExec(['sh', '-c', $command]);
        }

        // After setup, whose layers are cached: what a command writes to a service would be missing from the next run.
        foreach ($services as $service) {
            $name = $service->hostname();
            $this->serviceNames[] = $name;
            $this->env = $this->env->withServiceBinding($name, $service);
        }
    }

    #[DaggerFunction]
    #[Doc('What the module found in the project and what each check will run')]
    public function info(): string
    {
        $image = true === $this->customBase ? 'the base setting' : "php:{$this->phpVersion}-cli";
        $extensions = array_merge(
            array_map(static fn (string $name): string => "{$name} (composer.json or composer.lock)", $this->composerExtensions),
            array_map(static fn (string $name): string => "{$name} (setting)", $this->settingExtensions),
        );
        $lock = true === $this->hasComposerLock ? 'composer.lock' : 'no composer.lock';
        $tools = [] === $this->tools ? 'detected from configuration files' : 'tools setting: ' . implode(', ', $this->tools);

        return implode("\n", [
            "project       {$this->where()}",
            'php           ' . (true === $this->customBase ? $this->versionReason : "{$this->phpVersion}: {$this->versionReason}"),
            "image         {$image}",
            'extensions    ' . ([] === $extensions ? 'none to install' : implode(', ', $extensions)),
            "dependencies  {$this->dependencies->value} ({$lock})",
            'setup         ' . $this->describeSetup(),
            'services      ' . ([] === $this->serviceNames ? 'none' : implode(', ', $this->serviceNames)),
            "checks        {$tools}",
            '  composer-validate  ' . (true === $this->hasComposerJson ? 'composer.json' : 'no composer.json'),
            '  test               ' . $this->found('test', $this->testTrigger(), self::PHPUNIT_CONFIGS, 'phpunitArgs'),
            '  commands           ' . $this->found('commands', $this->commandCount(), ['commands setting'], 'commands'),
            '  phpstan            ' . $this->found('phpstan', $this->phpstanConfig, self::PHPSTAN_CONFIGS, 'phpstanConfig'),
            '  phpcs              ' . $this->found('phpcs', $this->phpcsConfig, self::PHPCS_CONFIGS, 'phpcsConfig'),
            '  mago-lint          ' . $this->found('mago-lint', $this->magoConfig, self::MAGO_CONFIGS, 'magoConfig'),
            '  mago-analyze       ' . $this->found('mago-analyze', $this->magoConfig, self::MAGO_CONFIGS, 'magoConfig'),
            'generators    applied by dagger generate, reported by dagger check as <name>/stale',
            '  cs-fixer           ' . $this->found('cs-fixer', $this->csFixerConfig, self::CS_FIXER_CONFIGS, 'csFixerConfig'),
            '  rector             ' . $this->found('rector', $this->rectorConfig, self::RECTOR_CONFIGS, 'rectorConfig'),
            '  mago-format        ' . $this->found('mago-format', $this->magoConfig, self::MAGO_CONFIGS, 'magoConfig'),
        ]) . "\n";
    }

    #[DaggerFunction]
    #[Doc('The project with PHP, its extensions and its Composer dependencies installed')]
    public function container(): Container
    {
        return $this->env;
    }

    #[DaggerFunction, Check]
    #[Doc('Validate composer.json and check that composer.lock is up to date')]
    public function composerValidate(): void
    {
        if ([] !== $this->tools && false === in_array('composer-validate', $this->tools, true)) {
            return;
        }

        if (false === $this->hasComposerJson) {
            throw new RuntimeException("No composer.json in {$this->where()}. Set the path setting to the directory of your PHP project.");
        }

        // With LOWEST and HIGHEST, composer.lock comes from the install, not from the project.
        $lock = Dependencies::Locked === $this->dependencies ? [] : ['--no-check-lock'];

        $this->env->withExec(['composer', 'validate', '--no-check-publish', ...$lock])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Run the tests: calls the phpunit function without arguments, when phpunit.xml, phpunit.dist.xml or phpunit.xml.dist exists or the phpunitArgs setting is set')]
    public function test(): void
    {
        if (false === $this->shouldRun('test', $this->testTrigger(), self::PHPUNIT_CONFIGS)) {
            return;
        }

        $this->phpunit()->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Run each command of the commands setting, and name all those that fail')]
    public function commands(): void
    {
        if (false === $this->shouldRun('commands', $this->commandCount(), ['a commands setting'])) {
            return;
        }

        // A project that does not build fails here once, rather than at every command.
        $this->env->sync();

        $failed = [];
        foreach ($this->commands as $command) {
            try {
                $this->env->withExec(['sh', '-c', $command])->sync();
            } catch (QueryError $error) {
                $failed[] = "- {$command} ({$error->getMessage()})";
            }
        }

        if ([] !== $failed) {
            throw new RuntimeException(count($failed) . ' of ' . count($this->commands) . " commands failed:\n" . implode("\n", $failed));
        }
    }

    #[DaggerFunction, Check]
    #[Doc('Run PHPStan, when phpstan.neon, phpstan.neon.dist or phpstan.dist.neon exists or the phpstanConfig setting names a file. Arguments come from the phpstanArgs setting')]
    public function phpstan(): void
    {
        if (false === $this->shouldRun('phpstan', $this->phpstanConfig, self::PHPSTAN_CONFIGS)) {
            return;
        }

        $this->phpstanRun($this->phpstanArgs)->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Check the coding standard with PHP_CodeSniffer, when .phpcs.xml, phpcs.xml, .phpcs.xml.dist or phpcs.xml.dist exists or the phpcsConfig setting names a file. Arguments come from the phpcsArgs setting')]
    public function phpcs(): void
    {
        if (false === $this->shouldRun('phpcs', $this->phpcsConfig, self::PHPCS_CONFIGS)) {
            return;
        }

        $standard = true === $this->fromSetting('phpcsConfig') ? ["--standard={$this->phpcsConfig}"] : [];

        $this->tool(
            "{$this->binDir}/phpcs",
            ['-q', ...$standard, ...$this->phpcsArgs],
            "{$this->phpcsConfig} exists but {$this->binDir}/phpcs does not: require squizlabs/php_codesniffer in require-dev or in the globalPackages setting.",
        )->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Lint the code with Mago, when mago.toml or another Mago configuration file exists or the magoConfig setting names one')]
    public function magoLint(): void
    {
        if (false === $this->shouldRun('mago-lint', $this->magoConfig, self::MAGO_CONFIGS)) {
            return;
        }

        $this->magoRun(['lint'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Analyze the code with Mago, when mago.toml or another Mago configuration file exists or the magoConfig setting names one')]
    public function magoAnalyze(): void
    {
        if (false === $this->shouldRun('mago-analyze', $this->magoConfig, self::MAGO_CONFIGS)) {
            return;
        }

        $this->magoRun(['analyze'])->sync();
    }

    #[DaggerFunction, Generate]
    #[Doc('Fix the code style with PHP-CS-Fixer, when .php-cs-fixer.php or .php-cs-fixer.dist.php exists or the csFixerConfig setting names a file')]
    public function csFixer(): Changeset
    {
        if (false === $this->shouldRun('cs-fixer', $this->csFixerConfig, self::CS_FIXER_CONFIGS)) {
            return self::noChanges();
        }

        return $this->changes($this->csFixerRun());
    }

    #[DaggerFunction, Generate]
    #[Doc('Refactor the code with Rector, when rector.php or rector.dist.php exists or the rectorConfig setting names a file. Arguments come from the rectorArgs setting')]
    public function rector(): Changeset
    {
        if (false === $this->shouldRun('rector', $this->rectorConfig, self::RECTOR_CONFIGS)) {
            return self::noChanges();
        }

        return $this->changes($this->rectorRun());
    }

    #[DaggerFunction, Generate]
    #[Doc('Format the code with Mago, when mago.toml or another Mago configuration file exists or the magoConfig setting names one')]
    public function magoFormat(): Changeset
    {
        if (false === $this->shouldRun('mago-format', $this->magoConfig, self::MAGO_CONFIGS)) {
            return self::noChanges();
        }

        return $this->changes($this->magoRun(['format']));
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction]
    #[Doc('Run PHPUnit with these arguments, or with those of the phpunitArgs setting when there are none, as the test check does')]
    public function phpunit(
        #[ListOfType('string')]
        #[Doc('PHPUnit arguments. They replace those of the phpunitArgs setting')]
        array $args = [],
    ): Container {
        return $this->phpunitRun($args);
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction]
    #[Doc('Run PHPUnit with code coverage and return the HTML report and clover.xml. Needs the pcov or xdebug extension')]
    public function coverage(
        #[ListOfType('string')]
        #[Doc('PHPUnit arguments. They replace those of the phpunitArgs setting')]
        array $args = [],
    ): Directory {
        $guard = 'php -r \'exit(extension_loaded("pcov") || extension_loaded("xdebug") ? 0 : 1);\''
            . ' || { echo "Coverage needs the pcov or xdebug extension: add one of them to the extensions setting." >&2; exit 1; }';
        $env = $this->env->withEnvVariable('XDEBUG_MODE', 'coverage')->withExec(['sh', '-c', $guard]);

        return $this->phpunitRun($args, ['--coverage-html', '/coverage/html', '--coverage-clover', '/coverage/clover.xml'], $env)
            ->directory('/coverage');
    }

    #[DaggerFunction]
    #[Doc('Generate a PHPStan baseline of the current errors')]
    public function phpstanBaseline(): File
    {
        $this->requireConfig('phpstan', $this->phpstanConfig, self::PHPSTAN_CONFIGS);

        $baseline = self::WORKDIR . '/phpstan-baseline.neon';

        return $this->phpstanRun(array_merge($this->phpstanArgs, ["--generate-baseline={$baseline}", '--allow-empty-baseline']))
            ->file($baseline);
    }

    #[DaggerFunction]
    #[Doc('Audit the locked dependencies for security advisories. Its result is cached with no expiry: a new cacheKey runs a new audit')]
    public function composerAudit(
        #[Doc('Any value. A value the cache has not seen, such as the date, runs a new audit')]
        string $cacheKey = '',
    ): Container {
        $env = '' === $cacheKey ? $this->env : $this->env->withEnvVariable('DAGGER_PHP_CACHE_KEY', $cacheKey);

        return $env->withExec(['composer', 'audit', '--locked']);
    }

    private static function resolveRoot(Workspace $ws, string $path): string
    {
        if ('' !== $path) {
            return '/' . ltrim(rtrim($path, '/'), '/');
        }

        try {
            $found = $ws->findUp('composer.json');
        } catch (Throwable) {
            return '/';
        }

        return '' === $found ? '/' : dirname('/' . ltrim($found, '/'));
    }

    /**
     * @param array<string, string> $configs the config settings, by name
     *
     * @return array{Directory, list<string>, bool} the project (empty when unreadable), the manifests to install from, and whether composer.json has path repositories
     */
    private function detect(Directory $project, string $version, array $configs): array
    {
        try {
            $entries = array_map(static fn (string $entry): string => rtrim($entry, '/'), $project->entries());
        } catch (Throwable) {
            $entries = [];
            $project = core()->directory();
        }

        $this->hasComposerJson = in_array('composer.json', $entries, true);
        $this->hasComposerLock = in_array('composer.lock', $entries, true);
        $this->phpunitConfig = self::first(self::PHPUNIT_CONFIGS, $entries);
        $this->phpstanConfig = $this->configFile($configs, 'phpstanConfig', self::PHPSTAN_CONFIGS, $entries);
        $this->csFixerConfig = $this->configFile($configs, 'csFixerConfig', self::CS_FIXER_CONFIGS, $entries);
        $this->rectorConfig = $this->configFile($configs, 'rectorConfig', self::RECTOR_CONFIGS, $entries);
        $this->phpcsConfig = $this->configFile($configs, 'phpcsConfig', self::PHPCS_CONFIGS, $entries);
        $this->magoConfig = $this->configFile($configs, 'magoConfig', self::MAGO_CONFIGS, $entries);

        $composer = true === $this->hasComposerJson ? self::decode(self::contents($project, 'composer.json')) ?? [] : [];
        $lock = true === $this->hasComposerLock ? self::decode(self::contents($project, 'composer.lock')) : null;
        $locked = Dependencies::Locked === $this->dependencies;

        $composerProject = new ComposerProject($composer, $lock, lockSetsVersion: $locked);
        [$this->phpVersion, $this->versionReason] = match (true) {
            $this->customBase => ['', 'the one of the base setting'],
            '' !== $version => [$version, 'version setting'],
            default => $composerProject->phpVersion(),
        };
        $this->composerExtensions = $composerProject->extensions();
        $this->binDir = $composerProject->binDir();
        $this->vendorDir = $composerProject->vendorDir();
        $this->requiredToolPackages = $composerProject->required(array_values(array_unique(array_merge(...array_values(self::TOOL_PACKAGES)))));

        $scripts = $composer['scripts'] ?? null;
        $this->skippedScripts = true === is_array($scripts)
            ? array_values(array_intersect(['post-install-cmd', 'post-update-cmd'], array_keys($scripts)))
            : [];

        $name = $composer['name'] ?? null;
        $this->projectName = true === is_string($name) ? $name : $this->where();

        $manifests = array_values(array_filter(
            ['composer.json', 'composer.lock', 'auth.json'],
            static fn (string $manifest): bool => true === in_array($manifest, $entries, true) && ('composer.lock' !== $manifest || $locked),
        ));

        return [$project, $manifests, $composerProject->hasPathRepositories()];
    }

    /**
     * @param list<string> $manifests
     * @param list<string> $packages
     * @param list<string> $ini
     * @param list<string> $environment
     * @param list<string> $installFlags
     * @param list<string> $globalPackages
     */
    private function build(
        Directory $project,
        array $manifests,
        bool $pathRepositories,
        ?Container $base,
        array $packages,
        array $ini,
        array $environment,
        ?Secret $composerAuth,
        array $installFlags,
        array $globalPackages,
        ?Stability $minimumStability,
    ): Container {
        $extensions = ComposerProject::installable(array_merge($this->composerExtensions, $this->settingExtensions));
        $packages = array_values(array_unique(array_merge(['git', 'unzip'], $packages)));
        sort($packages);

        $env = $base ?? core()->container()->from("php:{$this->phpVersion}-cli");
        if ([] !== $extensions) {
            $env = $env->withFile(
                '/usr/local/bin/install-php-extensions',
                core()->container()->from(self::EXTENSION_INSTALLER_IMAGE)->file('/usr/bin/install-php-extensions'),
            );
        }

        $env = $env
            ->withExec(['sh', '-c', self::setupScript($packages, $extensions)])
            ->withFile('/usr/local/bin/composer', core()->container()->from(self::COMPOSER_IMAGE)->file('/usr/bin/composer'))
            ->withNewFile(self::INI_DIR . '/zz-dagger-php.ini', implode("\n", ['memory_limit=-1', ...$ini]) . "\n")
            ->withEnvVariable('PHP_INI_SCAN_DIR', ':' . self::INI_DIR)
            ->withEnvVariable('COMPOSER_ALLOW_SUPERUSER', '1')
            ->withEnvVariable('COMPOSER_NO_INTERACTION', '1')
            ->withEnvVariable('COMPOSER_CACHE_DIR', '/composer-cache')
            ->withEnvVariable('PHP_CS_FIXER_IGNORE_ENV', '1')
            ->withMountedCache('/composer-cache', core()->cacheVolume('dagger-php-composer', mergeable: true))
            ->withWorkdir(self::WORKDIR);

        foreach ($environment as $variable) {
            if (false === str_contains($variable, '=')) {
                throw new InvalidArgumentException("The environment setting expects KEY=VALUE, got \"{$variable}\".");
            }

            [$name, $value] = explode('=', $variable, 2);
            $env = $env->withEnvVariable($name, $value);
        }

        if (null !== $composerAuth) {
            $env = $env->withSecretVariable('COMPOSER_AUTH', $composerAuth);
        }

        if ([] !== $globalPackages) {
            $env = self::withGlobalPackages($env, $globalPackages);
        }

        if (false === $this->hasComposerJson) {
            return $env->withDirectory(self::WORKDIR, $project);
        }

        // composer update writes its own composer.lock, which the project's must not overwrite.
        $sources = true === $this->hasComposerLock && Dependencies::Locked !== $this->dependencies
            ? $project->withoutFile('composer.lock')
            : $project;

        if (true === $pathRepositories) {
            // Composer reads path repositories during the install.
            $env = $env->withDirectory(self::WORKDIR, $sources);
        } else {
            foreach ($manifests as $manifest) {
                $env = $env->withFile(self::WORKDIR . "/{$manifest}", $project->file($manifest));
            }
        }

        if (null !== $minimumStability) {
            $env = $env->withExec(['composer', 'config', 'minimum-stability', $minimumStability->value]);
        }

        $install = [...$this->installCommand(), '--no-scripts', '--no-autoloader', '--no-progress', ...$installFlags];
        $resolution = $this->resolve($env, $installFlags);
        $env = null === $resolution
            ? $env->withExec($install)
            : $env->withEnvVariable(self::RESOLUTION_VARIABLE, $resolution)->withExec($install)->withoutEnvVariable(self::RESOLUTION_VARIABLE);

        if (true === $this->usesMago()) {
            // The mago package downloads its binary on its first run: once here, before the sources, for the three checks.
            $env = $env->withExec(['sh', '-c', self::MAGO_WARMUP, 'sh', "{$this->binDir}/mago"]);
        }

        return $env
            ->withDirectory(self::WORKDIR, $sources)
            ->withExec(['composer', 'dump-autoload', '--optimize']);
    }

    /**
     * Hash of the versions Composer picks now, so that a new release changes the install's cache key.
     *
     * @param list<string> $installFlags
     */
    private function resolve(Container $env, array $installFlags): ?string
    {
        // LOWEST picks the same versions at every run, and LOCKED with composer.lock takes them from it.
        if (Dependencies::Lowest === $this->dependencies || (Dependencies::Locked === $this->dependencies && true === $this->hasComposerLock)) {
            return null;
        }

        $update = Dependencies::Highest === $this->dependencies ? ['composer', 'update', '--prefer-stable'] : ['composer', 'update'];
        try {
            $lock = $env
                ->withEnvVariable('DAGGER_PHP_RESOLVED_AT', bin2hex(random_bytes(8)))
                ->withExec([...$update, '--no-install', '--no-scripts', '--no-progress', ...$installFlags])
                ->file(self::WORKDIR . '/composer.lock')
                ->contents();
        } catch (Throwable) {
            // The install then fails with Composer's own message.
            return null;
        }

        return hash('sha256', $lock);
    }

    private function usesMago(): bool
    {
        if ('' === $this->magoConfig) {
            return false;
        }

        return [] === $this->tools || [] !== array_intersect(self::MAGO_CHECKS, $this->tools);
    }

    /**
     * @return list<string>
     */
    private function installCommand(): array
    {
        return match ($this->dependencies) {
            Dependencies::Locked => ['composer', 'install'],
            Dependencies::Lowest => ['composer', 'update', '--prefer-lowest', '--prefer-stable'],
            Dependencies::Highest => ['composer', 'update', '--prefer-stable'],
        };
    }

    private function commandCount(): string
    {
        return [] === $this->commands ? '' : count($this->commands) . ' from the commands setting';
    }

    // What makes the test check run: a configuration file, the phpunitArgs setting, or both.
    private function testTrigger(): string
    {
        $args = implode(' ', $this->phpunitArgs);

        return match (true) {
            '' === $args => $this->phpunitConfig,
            '' === $this->phpunitConfig => "phpunit {$args}",
            default => "{$this->phpunitConfig}, with {$args}",
        };
    }

    /**
     * @param list<string> $args
     * @param list<string> $options
     */
    private function phpunitRun(array $args, array $options = [], ?Container $env = null): Container
    {
        return $this->tool(
            "{$this->binDir}/phpunit",
            [...$options, ...([] === $args ? $this->phpunitArgs : $args)],
            "{$this->binDir}/phpunit does not exist: require phpunit/phpunit in require-dev or in the globalPackages setting.",
            $env,
        );
    }

    /**
     * @param list<string> $args
     */
    private function phpstanRun(array $args): Container
    {
        $cache = 'dagger-php-phpstan-' . substr(md5($this->projectName), 0, 12);
        $config = true === $this->fromSetting('phpstanConfig') ? ["--configuration={$this->phpstanConfig}"] : [];

        return $this->tool(
            "{$this->binDir}/phpstan",
            ['analyse', '--no-progress', ...$config, ...$args],
            "{$this->phpstanConfig} exists but {$this->binDir}/phpstan does not: require phpstan/phpstan in require-dev or in the globalPackages setting.",
            $this->env->withMountedCache('/tmp/phpstan', core()->cacheVolume($cache)),
        );
    }

    private function csFixerRun(): Container
    {
        $config = true === $this->fromSetting('csFixerConfig') ? ["--config={$this->csFixerConfig}"] : [];

        return $this->tool(
            "{$this->binDir}/php-cs-fixer",
            ['fix', '--show-progress=none', '--using-cache=no', ...$config],
            "{$this->csFixerConfig} exists but {$this->binDir}/php-cs-fixer does not: require friendsofphp/php-cs-fixer in require-dev or in the globalPackages setting.",
        );
    }

    private function rectorRun(): Container
    {
        $config = true === $this->fromSetting('rectorConfig') ? ["--config={$this->rectorConfig}"] : [];

        return $this->tool(
            "{$this->binDir}/rector",
            ['process', '--no-progress-bar', ...$config, ...$this->rectorArgs],
            "{$this->rectorConfig} exists but {$this->binDir}/rector does not: require rector/rector in require-dev or in the globalPackages setting.",
        );
    }

    /**
     * @param list<string> $command
     */
    private function magoRun(array $command): Container
    {
        $config = true === $this->fromSetting('magoConfig') ? ['--config', $this->magoConfig] : [];

        return $this->tool(
            "{$this->binDir}/mago",
            [...$config, ...$command],
            "{$this->magoConfig} exists but {$this->binDir}/mago does not: require " . self::MAGO_PACKAGE . ' in require-dev or in the globalPackages setting.',
        );
    }

    /**
     * @param list<string> $args
     */
    private function tool(string $binary, array $args, string $missing, ?Container $env = null): Container
    {
        return ($env ?? $this->env)->withExec(['sh', '-c', self::TOOL_RUNNER, 'sh', $binary, $missing, ...$args]);
    }

    /**
     * @param list<string> $packages
     */
    private static function withGlobalPackages(Container $env, array $packages): Container
    {
        $env = $env->withEnvVariable('COMPOSER_HOME', self::COMPOSER_HOME);
        $requires = [];
        foreach ($packages as $package) {
            [$name, $constraint] = array_pad(preg_split('/[:=\s]+/', trim($package), 2), 2, '');
            $name = strtolower($name);
            if ('' === $name) {
                continue;
            }

            $env = $env->withExec(['composer', 'global', 'config', '--no-plugins', "allow-plugins.{$name}", 'true']);
            $requires[] = '' === $constraint ? $name : "{$name}:{$constraint}";
        }

        return $env
            ->withExec(['composer', 'global', 'require', '--no-progress', ...$requires])
            ->withEnvVariable('PATH', self::COMPOSER_HOME . '/vendor/bin:${PATH}', expand: true);
    }

    /**
     * @param list<string> $tools
     *
     * @return list<string>
     */
    private static function knownTools(array $tools): array
    {
        $unknown = array_diff($tools, self::TOOLS);
        if ([] !== $unknown) {
            throw new InvalidArgumentException('Unknown tools setting: ' . implode(', ', $unknown) . '. Known: ' . implode(', ', self::TOOLS) . '.');
        }

        return array_values($tools);
    }

    /**
     * @param list<string> $configs
     */
    private function shouldRun(string $tool, string $config, array $configs): bool
    {
        if ([] === $this->tools) {
            return '' !== $config;
        }

        if (false === in_array($tool, $this->tools, true)) {
            return false;
        }

        $this->requireConfig($tool, $config, $configs);

        return true;
    }

    /**
     * @param list<string> $configs
     */
    private function requireConfig(string $tool, string $config, array $configs): void
    {
        if ('' !== $config) {
            return;
        }

        $expected = implode(' or ', $configs);
        $hint = $this->hint($tool);

        throw new RuntimeException("{$tool} needs {$expected} in {$this->where()}, and none was found." . ('' === $hint ? '' : " {$hint}."));
    }

    private function fromSetting(string $setting): bool
    {
        return true === in_array($setting, $this->configSettings, true);
    }

    /**
     * @param array<string, string> $configs
     * @param list<string>          $candidates
     * @param list<string>          $entries
     */
    private function configFile(array $configs, string $setting, array $candidates, array $entries): string
    {
        $path = trim($configs[$setting] ?? '');
        if ('' === $path) {
            return self::first($candidates, $entries);
        }

        $this->configSettings[] = $setting;

        return $path;
    }

    private function hint(string $tool): string
    {
        foreach (self::TOOL_PACKAGES[$tool] ?? [] as $package) {
            if (true === in_array($package, $this->requiredToolPackages, true)) {
                return "{$package} is required, add a configuration file to run it";
            }
        }

        return '';
    }

    // The fixed project against the installed one, relative to the directory where the CLI applies it.
    private function changes(Container $fixed): Changeset
    {
        $after = $fixed->directory(self::WORKDIR)->filter(exclude: [$this->vendorDir]);
        $before = $this->env->directory(self::WORKDIR)->filter(exclude: [$this->vendorDir]);
        if ('' === $this->root) {
            return $after->changes($before);
        }

        $root = rtrim($this->root, '/') . '/';
        $cwd = rtrim($this->cwd, '/') . '/';
        if (true === str_starts_with($root, $cwd)) {
            $prefix = rtrim(substr($root, strlen($cwd)), '/');

            return '' === $prefix
                ? $after->changes($before)
                : core()->directory()->withDirectory($prefix, $after)->changes(core()->directory()->withDirectory($prefix, $before));
        }

        // A Changeset holds no path above the directory it applies from: below the project root, it covers that subdirectory only.
        $below = true === str_starts_with($cwd, $root) ? rtrim(substr($cwd, strlen($root)), '/') : '';
        if ('' === $below || false === $before->exists($below)) {
            return self::noChanges();
        }

        return $after->directory($below)->changes($before->directory($below));
    }

    private function describeSetup(): string
    {
        if ([] !== $this->setup) {
            return implode(' && ', $this->setup);
        }

        return [] === $this->skippedScripts
            ? 'none'
            : 'none (the install skips ' . implode(' and ', $this->skippedScripts) . ': put the commands your checks need in the setup setting)';
    }

    private static function noChanges(): Changeset
    {
        return core()->directory()->changes(core()->directory());
    }

    private function where(): string
    {
        return '' === $this->root ? 'the source directory' : $this->root;
    }

    /**
     * @param list<string> $packages
     * @param list<string> $extensions
     */
    private static function setupScript(array $packages, array $extensions): string
    {
        $packages = implode(' ', array_map(escapeshellarg(...), $packages));
        $extensions = implode(' ', array_map(escapeshellarg(...), $extensions));
        $install = '' === $extensions ? '' : "install-php-extensions {$extensions}";

        return <<<SH
            set -eu
            if command -v apt-get >/dev/null 2>&1; then
              apt-get update -qq
              DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends {$packages} >/dev/null
              rm -rf /var/lib/apt/lists/*
            elif command -v apk >/dev/null 2>&1; then
              apk add --no-cache {$packages} >/dev/null
            fi
            {$install}
            SH;
    }

    /**
     * @param list<string> $candidates
     * @param list<string> $entries
     */
    private static function first(array $candidates, array $entries): string
    {
        foreach ($candidates as $candidate) {
            if (true === in_array($candidate, $entries, true)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * @param list<string> $candidates
     */
    private function found(string $tool, string $config, array $candidates, string $setting): string
    {
        if (true === $this->fromSetting($setting)) {
            return "{$config} ({$setting} setting)";
        }

        if ('' !== $config) {
            return $config;
        }

        $hint = $this->hint($tool);

        return 'not configured (no ' . implode(', ', $candidates) . ')' . ('' === $hint ? '' : ": {$hint}");
    }

    private static function contents(Directory $project, string $path): ?string
    {
        try {
            return $project->file($path)->contents();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<mixed>|null
     */
    private static function decode(?string $json): ?array
    {
        if (null === $json) {
            return null;
        }

        $data = json_decode($json, true);

        return true === is_array($data) ? $data : null;
    }
}
