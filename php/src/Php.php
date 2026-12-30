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
use Dagger\ChangesetsMergeConflict;
use Dagger\Container;
use Dagger\Directory;
use Dagger\File;
use Dagger\Secret;
use Dagger\Service;
use Dagger\Workspace;
use GraphQL\Exception\QueryError;
use InvalidArgumentException;
use RuntimeException;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function explode;
use function hash;
use function implode;
use function in_array;
use function ltrim;
use function preg_replace_callback;
use function random_bytes;
use function rtrim;
use function str_pad;
use function str_starts_with;
use function trim;

use function Dagger\core;

#[DaggerObject]
#[Doc('PHP toolchain configured from composer.json: checks for Composer, PHPUnit, PHPStan, PHP_CodeSniffer, Mago and the commands of the project, generators for PHP-CS-Fixer, Rector, Mago and the code generation of the project')]
final class Php
{
    // Where the cache function saves the caches, in the project.
    private const CACHE_DIR = '.dagger-php-cache';
    private const DEFAULT_EXCLUDE = ['vendor', '.dagger', self::CACHE_DIR, '**/.git', '**/node_modules'];

    // The configuration files that make a tool run, in the order it looks for them.
    private const CONFIGS = [
        'phpunit' => ['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'],
        'phpstan' => ['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon', '.phpstan.neon', '.phpstan.neon.dist', '.phpstan.dist.neon'],
        'phpcs' => ['.phpcs.xml', 'phpcs.xml', '.phpcs.xml.dist', 'phpcs.xml.dist'],
        'mago' => ['mago.toml', 'mago.yaml', 'mago.yml', 'mago.json', 'mago.dist.toml', 'mago.dist.yaml', 'mago.dist.yml', 'mago.dist.json'],
        'csFixer' => ['.php-cs-fixer.php', '.php-cs-fixer.dist.php'],
        'rector' => ['rector.php', 'rector.dist.php'],
    ];

    #[DaggerFunction]
    #[Doc('PHP minor version the project runs on. Empty with the base setting, which brings its own')]
    public string $phpVersion = '';

    // Workspace paths of the project, and of the directory where the CLI applies a returned Changeset.
    private string $root;

    private string $cwd;

    private string $vendorDir;

    private bool $hasComposerJson;

    private bool $requiresPackages;

    /** @var list<string> keys of CONFIGS whose configuration file exists */
    #[ListOfType('string')]
    private array $configured = [];

    private string $report;

    private string $phpstanCache;

    private string $csFixerCache;

    private ?Directory $savedCache = null;

    private Container $env;

    /**
     * @param list<string> $extensions
     * @param list<string> $packages
     * @param list<string> $ini
     * @param list<string> $environment
     * @param list<string> $installFlags
     * @param list<string> $globalPackages
     * @param list<string> $exclude
     * @param list<string> $setup
     * @param list<Service> $services
     * @param list<string> $commands
     * @param list<string> $codegen
     * @param list<string> $phpunitArgs
     * @param list<string> $phpstanArgs
     * @param list<string> $phpcsArgs
     * @param list<string> $csFixerArgs
     * @param list<string> $rectorArgs
     */
    #[DaggerFunction]
    public function __construct(
        #[Doc('The workspace, filled in by Dagger')]
        Workspace $ws,
        #[Doc('Project directory to use instead of the one of the path setting')]
        ?Directory $source = null,
        #[Doc('Directory of the project, relative to the workspace root. Empty: the nearest composer.json above the current directory')]
        string $path = '',
        #[Doc('PHP minor version, such as 8.4. Empty: the lowest version composer.json and composer.lock allow')]
        string $version = '',
        #[Doc('Container to start from instead of the official php image. It must provide PHP, and excludes the version setting')]
        ?Container $base = null,
        #[ListOfType('string')]
        #[Doc('PHP extensions to install, on top of the ext-* requirements of composer.json and composer.lock')]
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
        private Dependencies $dependencies = Dependencies::Locked,
        #[Doc('minimum-stability for LOWEST and HIGHEST. Empty: the one of composer.json')]
        ?Stability $minimumStability = null,
        #[ListOfType('string')]
        #[Doc('Extra flags for composer install or composer update')]
        array $installFlags = [],
        #[Doc('Value of COMPOSER_AUTH, for private packages')]
        ?Secret $composerAuth = null,
        #[ListOfType('string')]
        #[Doc('Composer packages to install globally before the project, as vendor/package, optionally followed by a constraint after :, = or a space. Their plugins are allowed, and their binaries are in the PATH')]
        array $globalPackages = [],
        #[ListOfType('string')]
        #[Doc('Paths to leave out of the project, on top of vendor, .dagger, .git and node_modules. A pattern that starts with ! takes a path back')]
        array $exclude = [],
        #[ListOfType('string')]
        #[Doc('Shell commands to run in the project once it is installed, such as the build of a cache or of assets')]
        array $setup = [],
        #[ListOfType(Service::class)]
        #[Doc('Services that the checks, generators and functions reach by their hostname, such as a database')]
        array $services = [],
        #[ListOfType('string')]
        #[Doc('Shell commands of the commands check, such as the linters of a framework')]
        private array $commands = [],
        #[ListOfType('string')]
        #[Doc('Shell commands of the codegen generator, which write files to commit, such as a generated documentation. They run in parallel: join with && those that depend on each other')]
        private array $codegen = [],
        #[ListOfType('string')]
        #[Doc('Default arguments of PHPUnit, for the test check and for the phpunit and coverage functions')]
        private array $phpunitArgs = [],
        #[ListOfType('string')]
        #[Doc('Default arguments of phpstan analyse')]
        private array $phpstanArgs = [],
        #[ListOfType('string')]
        #[Doc('Default arguments of phpcs')]
        private array $phpcsArgs = [],
        #[ListOfType('string')]
        #[Doc('Default arguments of php-cs-fixer fix')]
        private array $csFixerArgs = [],
        #[ListOfType('string')]
        #[Doc('Default arguments of rector process')]
        private array $rectorArgs = [],
    ) {
        if (null !== $minimumStability && Dependencies::Locked === $dependencies) {
            throw new InvalidArgumentException('The minimumStability setting needs the dependencies setting LOWEST or HIGHEST: LOCKED runs composer install, which leaves composer.json as it is.');
        }

        if (null !== $base && '' !== $version) {
            throw new InvalidArgumentException("The version setting ({$version}) has no effect with the base setting, whose image decides the PHP version. Remove one of them.");
        }

        $this->root = null === $source ? self::projectRoot($ws, $path) : '/';
        $this->cwd = null === $source ? '/' . trim($ws->cwd(), '/') : '/';
        $excluded = [...self::DEFAULT_EXCLUDE, ...$exclude];
        $project = null === $source
            ? $ws->directory($this->root, exclude: $excluded, gitignore: true)
            : $source->filter(exclude: $excluded);

        $entries = $project->entries();
        $configs = array_filter(array_map(static fn (array $names): string => array_values(array_intersect($names, $entries))[0] ?? '', self::CONFIGS));
        $this->configured = array_keys($configs);
        $this->hasComposerJson = in_array('composer.json', $entries, true);
        $hasLock = in_array('composer.lock', $entries, true);
        $composer = new ComposerProject(
            true === $this->hasComposerJson ? $project->file('composer.json')->contents() : '',
            true === $hasLock ? $project->file('composer.lock')->contents() : '',
        );
        $this->requiresPackages = $composer->requiresPackages();
        $this->vendorDir = $composer->vendorDir();

        [$this->phpVersion, $reason] = match (true) {
            null !== $base => ['', 'the one of the base setting'],
            '' !== $version => [$version, 'version setting'],
            default => $composer->phpVersion(withLock: Dependencies::Locked === $dependencies),
        };
        $extensions = $composer->extensions($extensions);

        $env = ProjectContainer::withPhp($base ?? core()->container()->from("php:{$this->phpVersion}-cli"), $packages, $extensions, $ini);
        $env = ProjectContainer::withEnvironment($env, $environment);
        $env = null === $composerAuth ? $env : $env->withSecretVariable('COMPOSER_AUTH', $composerAuth);
        $env = ProjectContainer::withGlobalPackages($env, $globalPackages);
        $env = false === $this->hasComposerJson ? $env->withDirectory(ProjectContainer::WORKDIR, $project) : ProjectContainer::withDependencies(
            $env,
            // composer update writes its own composer.lock, which the one of the project must not overwrite.
            Dependencies::Locked === $dependencies ? $project : $project->withoutFile('composer.lock'),
            $composer,
            $dependencies,
            $minimumStability,
            locked: true === $hasLock && Dependencies::Locked === $dependencies,
            flags: $installFlags,
            mago: true === isset($configs['mago']),
        );
        $env = ProjectContainer::withProjectTools($env, $composer, $setup);
        // What tells the rows of a matrix apart, as PHPStan and PHP-CS-Fixer discard the cache of another PHP version or configuration.
        $environmentKey = [$composer->name(), $this->root, $this->phpVersion, $dependencies->value, $minimumStability?->value, ...$environment];
        $this->phpstanCache = 'phpstan-' . hash('xxh3', implode(' ', [...$environmentKey, ...$phpstanArgs]));
        $this->csFixerCache = 'cs-fixer-' . hash('xxh3', implode(' ', [...$environmentKey, ...$csFixerArgs]));
        // Without gitignore: Git ignores this directory.
        $saved = null === $source ? $ws->directory($this->root, include: [self::CACHE_DIR]) : $source->filter(include: [self::CACHE_DIR]);
        $this->savedCache = [] === $saved->entries() ? null : $saved->directory(self::CACHE_DIR);

        // After setup, whose layers are cached: what a command writes to a service would be missing from the next run.
        $hostnames = [];
        foreach ($services as $service) {
            $hostnames[] = $service->hostname();
            $env = $env->withServiceBinding($service->hostname(), $service);
        }

        $this->env = $env;
        $this->report = $this->describe([
            'project' => null === $source ? $this->root : 'the source argument',
            'php' => ltrim("{$this->phpVersion}: {$reason}", ': '),
            'extensions' => implode(', ', $extensions),
            'dependencies' => match (true) {
                Dependencies::Locked !== $dependencies => $dependencies->value,
                true === $hasLock => 'locked, from composer.lock',
                default => 'locked, without a composer.lock',
            },
            'setup' => self::describeSetup($setup, $composer->installScripts()),
            'services' => implode(', ', $hostnames),
        ], $configs);
    }

    #[DaggerFunction]
    #[Doc('What the module found in the project and what each check and generator will run')]
    public function info(): string
    {
        return $this->report;
    }

    #[DaggerFunction]
    #[Doc('The project with PHP, its extensions and its Composer dependencies installed')]
    public function container(): Container
    {
        return $this->env;
    }

    #[DaggerFunction]
    #[Doc('The caches of PHPStan and PHP-CS-Fixer, to save in .dagger-php-cache at the root of the project: the tools start from it when the engine has no cache')]
    public function cache(
        #[Doc('The workspace, filled in by Dagger, which caches no function that takes it')]
        Workspace $ws,
    ): Directory {
        return ProjectContainer::savedCaches($this->env, ['phpstan' => $this->phpstanCache, 'cs-fixer' => $this->csFixerCache], $this->savedCache);
    }

    #[DaggerFunction, Check]
    #[Doc('Validate composer.json and check that composer.lock is up to date')]
    public function composerValidate(): void
    {
        if (false === $this->hasComposerJson) {
            throw new RuntimeException("No composer.json in {$this->root}. Set the path setting to the directory of your PHP project.");
        }

        // With LOWEST and HIGHEST, composer.lock comes from the install, not from the project.
        $lock = Dependencies::Locked === $this->dependencies ? [] : ['--no-check-lock'];

        $this->env->withExec([ProjectContainer::COMPOSER, 'validate', '--no-check-publish', ...$lock])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Look for security advisories on the installed versions. Runs again at every call, as an advisory is not a change of the project')]
    public function composerAudit(
        #[Doc('The workspace, filled in by Dagger, which caches no function that takes it')]
        Workspace $ws,
    ): void {
        if (true === $this->requiresPackages) {
            $this->env->withEnvVariable('DAGGER_PHP_AUDITED_AT', bin2hex(random_bytes(8)))->withExec([ProjectContainer::COMPOSER, 'audit', '--locked'])->sync();
        }
    }

    #[DaggerFunction, Check]
    #[Doc('Run the tests: calls the phpunit function without arguments')]
    public function test(): void
    {
        if (true === $this->runs('phpunit', $this->phpunitArgs)) {
            $this->phpunit()->sync();
        }
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction]
    #[Doc('Run PHPUnit and return its container, for its output or a report file')]
    public function phpunit(
        #[ListOfType('string')]
        #[Doc('Arguments of this run, instead of those of the phpunitArgs setting')]
        array $args = [],
    ): Container {
        return $this->env->withExec(['phpunit', ...self::args($args, $this->phpunitArgs)]);
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction]
    #[Doc('Run PHPUnit with code coverage and return the HTML report and clover.xml. Needs the pcov or xdebug extension')]
    public function coverage(
        #[ListOfType('string')]
        #[Doc('Arguments of this run, instead of those of the phpunitArgs setting')]
        array $args = [],
    ): Directory {
        $guard = 'php -r \'exit(extension_loaded("pcov") || extension_loaded("xdebug") ? 0 : 1);\''
            . ' || { echo "Coverage needs the pcov or xdebug extension: add one of them to the extensions setting." >&2; exit 1; }';

        return $this->env
            ->withEnvVariable('XDEBUG_MODE', 'coverage')
            ->withExec(['sh', '-c', $guard])
            ->withExec(['phpunit', '--coverage-html', '/coverage/html', '--coverage-clover', '/coverage/clover.xml', ...self::args($args, $this->phpunitArgs)])
            ->directory('/coverage');
    }

    #[DaggerFunction, Check]
    #[Doc('Run each command of the commands setting, and name all those that fail')]
    public function commands(): void
    {
        if ([] === $this->commands) {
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

    /**
     * @param list<string> $args
     */
    #[DaggerFunction, Check]
    #[Doc('Run PHPStan')]
    public function phpstan(
        #[ListOfType('string')]
        #[Doc('Arguments of this run, instead of those of the phpstanArgs setting')]
        array $args = [],
    ): void {
        $args = self::args($args, $this->phpstanArgs);
        if (true === $this->runs('phpstan', $args)) {
            ProjectContainer::withCache($this->env, 'phpstan', $this->phpstanCache, $this->savedCache)->withExec(['phpstan', 'analyse', '--no-progress', ...$args])->sync();
        }
    }

    #[DaggerFunction]
    #[Doc('Generate a PHPStan baseline of the current errors, with the phpstanArgs setting')]
    public function phpstanBaseline(): File
    {
        // At the root of the project: the paths of a baseline are relative to its directory.
        return ProjectContainer::withCache($this->env, 'phpstan', $this->phpstanCache, $this->savedCache)
            ->withExec(['phpstan', 'analyse', '--no-progress', ...$this->phpstanArgs, '--generate-baseline=phpstan-baseline.neon', '--allow-empty-baseline'])
            ->file('phpstan-baseline.neon');
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction, Check]
    #[Doc('Check the coding standard with PHP_CodeSniffer')]
    public function phpcs(
        #[ListOfType('string')]
        #[Doc('Arguments of this run, instead of those of the phpcsArgs setting')]
        array $args = [],
    ): void {
        $this->run('phpcs', ['phpcs', '-q'], $args, $this->phpcsArgs)?->sync();
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction, Check]
    #[Doc('Lint the code with Mago')]
    public function magoLint(
        #[ListOfType('string')]
        #[Doc('Arguments of this run')]
        array $args = [],
    ): void {
        $this->run('mago', ['mago', 'lint'], $args)?->sync();
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction, Check]
    #[Doc('Analyze the code with Mago')]
    public function magoAnalyze(
        #[ListOfType('string')]
        #[Doc('Arguments of this run')]
        array $args = [],
    ): void {
        $this->run('mago', ['mago', 'analyze'], $args)?->sync();
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction, Generate]
    #[Doc('Format the code with Mago')]
    public function magoFormat(
        #[ListOfType('string')]
        #[Doc('Arguments of this run')]
        array $args = [],
    ): Changeset {
        return $this->changes($this->run('mago', ['mago', 'format'], $args));
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction, Generate]
    #[Doc('Fix the code style with PHP-CS-Fixer')]
    public function csFixer(
        #[ListOfType('string')]
        #[Doc('Arguments of this run, instead of those of the csFixerArgs setting')]
        array $args = [],
    ): Changeset {
        $args = self::args($args, $this->csFixerArgs);
        if (false === $this->runs('csFixer', $args)) {
            return $this->changes(null);
        }

        return $this->changes(ProjectContainer::withCache($this->env, 'cs-fixer', $this->csFixerCache, $this->savedCache)
            ->withExec(['php-cs-fixer', 'fix', '--show-progress=none', '--cache-file=' . ProjectContainer::CACHES['cs-fixer'] . '/cache.json', ...$args]));
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction, Generate]
    #[Doc('Refactor the code with Rector')]
    public function rector(
        #[ListOfType('string')]
        #[Doc('Arguments of this run, instead of those of the rectorArgs setting')]
        array $args = [],
    ): Changeset {
        return $this->changes($this->run('rector', ['rector', 'process', '--no-progress-bar'], $args, $this->rectorArgs));
    }

    #[DaggerFunction, Generate]
    #[Doc('Run the commands of the codegen setting in parallel, and return all their changes. Fails when two of them change the same file')]
    public function codegen(): Changeset
    {
        // The PHP client does not turn the objects of a list into their ID.
        $changes = array_map(
            fn (string $command): string => $this->changes($this->env->withExec(['sh', '-c', $command]))->id()->getValue(),
            $this->codegen,
        );

        $merged = $this->changes(null)->withChangesets($changes, ChangesetsMergeConflict::FAIL_EARLY);

        try {
            $merged->sync();
        } catch (QueryError $error) {
            // The engine names the Changesets in conflict by their position in the list.
            $command = fn (string $position): string => "\"{$this->codegen[(int) $position]}\"";
            $message = preg_replace_callback(
                '/changesets (\d+) and (\d+)/',
                static fn (array $pair): string => "{$command($pair[1])} and {$command($pair[2])}",
                $error->getMessage(),
            );
            if ($message === $error->getMessage()) {
                throw $error;
            }

            throw new RuntimeException("{$message}\nJoin with && the commands of the codegen setting that change the same file.", previous: $error);
        }

        return $merged;
    }

    /**
     * @param list<string> $args
     * @param list<string> $default
     *
     * @return list<string>
     */
    private static function args(array $args, array $default): array
    {
        return [] === $args ? $default : $args;
    }

    /**
     * @param list<string> $args
     */
    private function runs(string $tool, array $args): bool
    {
        return [] !== $args || true === in_array($tool, $this->configured, true);
    }

    /**
     * @param list<string> $command
     * @param list<string> $args
     * @param list<string> $default
     *
     * @return Container|null null when the tool has neither a configuration file nor arguments
     */
    private function run(string $tool, array $command, array $args, array $default = []): ?Container
    {
        $args = self::args($args, $default);

        return true === $this->runs($tool, $args) ? $this->env->withExec([...$command, ...$args]) : null;
    }

    private function changes(?Container $fixed): Changeset
    {
        $none = core()->directory();
        if (null === $fixed) {
            return $none->changes($none);
        }

        // Files that .gitignore excludes never reach the project: a change to one that setup writes would come back at every run.
        $project = static fn (Container $env): Directory => $env->directory(ProjectContainer::WORKDIR)->filter(gitignore: true);
        $before = $project($this->env)->withoutDirectory($this->vendorDir);
        $after = $project($fixed)->withoutDirectory($this->vendorDir);
        // The CLI applies a Changeset from the current directory, and nothing above it.
        if (true === str_starts_with("{$this->root}/", rtrim($this->cwd, '/') . '/')) {
            return $none->withDirectory($this->root, $after)->directory($this->cwd)
                ->changes($none->withDirectory($this->root, $before)->directory($this->cwd));
        }

        if (false === $after->changes($before)->isEmpty()) {
            throw new RuntimeException("There are changes to apply, and Dagger applies none above the current directory. Run this from {$this->root}, the project in the workspace.");
        }

        return $none->changes($none);
    }

    private static function projectRoot(Workspace $ws, string $path): string
    {
        return '' === $path
            ? dirname('/' . trim($ws->findUp('composer.json'), '/'))
            : '/' . implode('/', array_diff(explode('/', $path), ['', '.']));
    }

    /**
     * @param array<string, string> $project
     * @param array<string, string> $configs the configuration file of each tool that has one
     */
    private function describe(array $project, array $configs): string
    {
        $tool = static function (string $tool, array $args) use ($configs): string {
            $runs = array_filter([$configs[$tool] ?? '', [] === $args ? '' : "{$tool}Args: " . implode(' ', $args)]);
            if ([] !== $runs) {
                return implode(', ', $runs);
            }

            return 'nothing to run: no ' . implode(', ', self::CONFIGS[$tool]);
        };

        $sections = [
            '' => $project,
            "\nchecks\n" => [
                'composer-validate' => true === $this->hasComposerJson ? 'composer.json' : 'fails: no composer.json',
                'composer-audit' => true === $this->requiresPackages ? 'the installed versions' : 'nothing to run: composer.json requires no package',
                'test' => $tool('phpunit', $this->phpunitArgs),
                'commands' => [] === $this->commands ? 'nothing to run: no commands setting' : count($this->commands) . ' of the commands setting',
                'phpstan' => $tool('phpstan', $this->phpstanArgs),
                'phpcs' => $tool('phpcs', $this->phpcsArgs),
                'mago-lint' => $tool('mago', []),
                'mago-analyze' => $tool('mago', []),
            ],
            "\ngenerators, which dagger check runs as <name>/stale\n" => [
                'cs-fixer' => $tool('csFixer', $this->csFixerArgs),
                'rector' => $tool('rector', $this->rectorArgs),
                'mago-format' => $tool('mago', []),
                'codegen' => [] === $this->codegen ? 'nothing to run: no codegen setting' : count($this->codegen) . ' of the codegen setting',
            ],
        ];

        $report = '';
        foreach ($sections as $title => $rows) {
            $report .= $title;
            foreach ($rows as $name => $value) {
                $report .= str_pad($name, 19) . ('' === $value ? 'none' : $value) . "\n";
            }
        }

        return $report;
    }

    /**
     * @param list<string> $setup
     * @param list<string> $scripts
     */
    private static function describeSetup(array $setup, array $scripts): string
    {
        return match (true) {
            [] !== $setup => implode(' && ', $setup),
            [] === $scripts => '',
            default => 'none, and the install skips ' . implode(' and ', $scripts) . ': put the commands your checks need in the setup setting',
        };
    }
}
