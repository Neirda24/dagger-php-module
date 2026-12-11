<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\Check;
use Dagger\Attribute\DaggerFunction;
use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;
use Dagger\Attribute\ListOfType;
use Dagger\Changeset;
use Dagger\Container;
use Dagger\Directory;
use Dagger\File;
use Dagger\Secret;
use Dagger\Workspace;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function array_diff;
use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function dirname;
use function escapeshellarg;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function ltrim;
use function md5;
use function rtrim;
use function sort;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

use function Dagger\core;

#[DaggerObject]
#[Doc('PHP toolchain: Composer, PHPUnit, PHPStan and PHP-CS-Fixer checks, configured from composer.json')]
final class Php
{
    private const COMPOSER_IMAGE = 'composer:2';
    private const EXTENSION_INSTALLER_IMAGE = 'mlocati/php-extension-installer:2';
    private const WORKDIR = '/app';
    private const INI_DIR = '/etc/dagger-php';
    private const TOOLS = ['composer-validate', 'phpunit', 'phpstan', 'cs-fixer'];
    private const DEFAULT_EXCLUDE = ['vendor', '.dagger', '**/.git', '**/node_modules'];
    private const PHPUNIT_CONFIGS = ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'];
    private const PHPSTAN_CONFIGS = ['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'];
    private const CS_FIXER_CONFIGS = ['.php-cs-fixer.php', '.php-cs-fixer.dist.php'];

    #[DaggerFunction]
    #[Doc('PHP minor version the project runs on')]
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
     * @param list<string> $phpunitArgs
     * @param list<string> $phpstanArgs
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
        #[Doc('Container to start from instead of the official php image. It must provide PHP')]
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
        #[Doc('How Composer installs the dependencies')]
        Dependencies $dependencies = Dependencies::Locked,
        #[ListOfType('string')]
        #[Doc('Extra flags for composer install or composer update')]
        array $installFlags = [],
        #[Doc('Value of COMPOSER_AUTH, for private packages')]
        ?Secret $composerAuth = null,
        #[ListOfType('string')]
        #[Doc('Checks to run: composer-validate, phpunit, phpstan, cs-fixer. Empty: every check whose configuration file is found. A listed check without its configuration fails')]
        array $tools = [],
        #[ListOfType('string')]
        #[Doc('Paths to leave out of the project, on top of vendor, .dagger, .git and node_modules')]
        array $exclude = [],
        #[ListOfType('string')]
        #[Doc('Arguments added to every PHPUnit run')]
        array $phpunitArgs = [],
        #[ListOfType('string')]
        #[Doc('Arguments added to every PHPStan run')]
        array $phpstanArgs = [],
    ) {
        $this->root = null === $source ? self::resolveRoot($ws, $path) : '';
        $this->cwd = null === $source ? '/' . trim($ws->cwd(), '/') : '/';
        $this->dependencies = $dependencies;
        $this->customBase = null !== $base;
        $this->settingExtensions = ComposerProject::installable($extensions);
        $this->tools = self::knownTools($tools);
        $this->phpunitArgs = $phpunitArgs;
        $this->phpstanArgs = $phpstanArgs;

        $excluded = array_merge(self::DEFAULT_EXCLUDE, $exclude);
        $project = null === $source
            ? $ws->directory($this->root, exclude: $excluded, gitignore: true)
            : $source->filter(exclude: $excluded);

        [$project, $manifests, $pathRepositories] = $this->detect($project, $version);
        $this->env = $this->build($project, $manifests, $pathRepositories, $base, $packages, $ini, $environment, $composerAuth, $installFlags);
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
            "php           {$this->phpVersion}: {$this->versionReason}",
            "image         {$image}",
            'extensions    ' . ([] === $extensions ? 'none to install' : implode(', ', $extensions)),
            "dependencies  {$this->dependencies->value} ({$lock})",
            "checks        {$tools}",
            '  composer-validate  ' . (true === $this->hasComposerJson ? 'composer.json' : 'no composer.json'),
            '  phpunit            ' . self::found($this->phpunitConfig, self::PHPUNIT_CONFIGS),
            '  phpstan            ' . self::found($this->phpstanConfig, self::PHPSTAN_CONFIGS),
            '  cs-fixer           ' . self::found($this->csFixerConfig, self::CS_FIXER_CONFIGS),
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

        $this->env->withExec(['composer', 'validate', '--no-check-publish'])->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Run PHPUnit, when phpunit.xml.dist, phpunit.xml or phpunit.dist.xml exists. Arguments come from the phpunitArgs setting')]
    public function phpunit(): void
    {
        if (false === $this->shouldRun('phpunit', $this->phpunitConfig, self::PHPUNIT_CONFIGS)) {
            return;
        }

        $this->tool(
            "{$this->binDir}/phpunit",
            $this->phpunitArgs,
            "{$this->phpunitConfig} exists but {$this->binDir}/phpunit does not: require phpunit/phpunit in require-dev.",
        )->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Run PHPStan, when phpstan.neon, phpstan.neon.dist or phpstan.dist.neon exists. Arguments come from the phpstanArgs setting')]
    public function phpstan(): void
    {
        if (false === $this->shouldRun('phpstan', $this->phpstanConfig, self::PHPSTAN_CONFIGS)) {
            return;
        }

        $this->phpstanRun($this->phpstanArgs)->sync();
    }

    #[DaggerFunction, Check]
    #[Doc('Check the code style with PHP-CS-Fixer, when .php-cs-fixer.php or .php-cs-fixer.dist.php exists')]
    public function csFixer(): void
    {
        if (false === $this->shouldRun('cs-fixer', $this->csFixerConfig, self::CS_FIXER_CONFIGS)) {
            return;
        }

        $this->csFixerRun(['--dry-run', '--diff'])->sync();
    }

    #[DaggerFunction]
    #[Doc('Fix the code style with PHP-CS-Fixer, as changes to apply to the workspace')]
    public function csFixerFix(): Changeset
    {
        $this->requireConfig('cs-fixer', $this->csFixerConfig, self::CS_FIXER_CONFIGS);

        $prefix = $this->changesPrefix();
        $fixed = $this->csFixerRun([])->directory(self::WORKDIR)->filter(exclude: [$this->vendorDir]);
        $original = $this->env->directory(self::WORKDIR)->filter(exclude: [$this->vendorDir]);
        if ('' === $prefix) {
            return $fixed->changes($original);
        }

        return core()->directory()->withDirectory($prefix, $fixed)
            ->changes(core()->directory()->withDirectory($prefix, $original));
    }

    /**
     * @param list<string> $args
     */
    #[DaggerFunction]
    #[Doc('Run PHPUnit with code coverage and return the HTML report and clover.xml. Needs the pcov or xdebug extension')]
    public function coverage(
        #[ListOfType('string')]
        #[Doc('Extra PHPUnit arguments')]
        array $args = [],
    ): Directory {
        $this->requireConfig('phpunit', $this->phpunitConfig, self::PHPUNIT_CONFIGS);

        $guard = 'php -r \'exit(extension_loaded("pcov") || extension_loaded("xdebug") ? 0 : 1);\''
            . ' || { echo "Coverage needs the pcov or xdebug extension: add one of them to the extensions setting." >&2; exit 1; }; exec "$@"';

        return $this->env
            ->withEnvVariable('XDEBUG_MODE', 'coverage')
            ->withExec([
                'sh', '-c', $guard, 'sh', "{$this->binDir}/phpunit",
                '--coverage-html', '/coverage/html', '--coverage-clover', '/coverage/clover.xml',
                ...$this->phpunitArgs, ...$args,
            ])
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
    #[Doc('Audit the locked dependencies for security advisories. Not a check: a function result is cached until composer.lock changes')]
    public function composerAudit(): Container
    {
        return $this->env->withExec(['composer', 'audit', '--locked']);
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
     * @return array{Directory, list<string>, bool} the project (empty when unreadable), the manifests to install from, and whether composer.json has path repositories
     */
    private function detect(Directory $project, string $version): array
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
        $this->phpstanConfig = self::first(self::PHPSTAN_CONFIGS, $entries);
        $this->csFixerConfig = self::first(self::CS_FIXER_CONFIGS, $entries);

        $composer = true === $this->hasComposerJson ? self::decode(self::contents($project, 'composer.json')) ?? [] : [];
        $lock = true === $this->hasComposerLock ? self::decode(self::contents($project, 'composer.lock')) : null;
        $locked = Dependencies::Locked === $this->dependencies;

        $composerProject = new ComposerProject($composer, $lock, lockSetsVersion: $locked);
        [$this->phpVersion, $this->versionReason] = '' !== $version
            ? [$version, 'version setting']
            : $composerProject->phpVersion();
        $this->composerExtensions = $composerProject->extensions();
        $this->binDir = $composerProject->binDir();
        $this->vendorDir = $composerProject->vendorDir();

        $name = $composer['name'] ?? null;
        $this->projectName = true === is_string($name) ? $name : $this->where();

        $manifests = array_values(array_filter(
            ['composer.json', 'composer.lock', 'auth.json'],
            static fn (string $manifest): bool => true === in_array($manifest, $entries, true) && ('composer.lock' !== $manifest || $locked),
        ));

        return [$project, $manifests, $composerProject->hasPathRepositories()];
    }

    /**
     * @param list<string> $packages
     * @param list<string> $ini
     * @param list<string> $environment
     * @param list<string> $installFlags
     */
    /**
     * @param list<string> $manifests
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
            ->withMountedCache('/composer-cache', core()->cacheVolume('dagger-php-composer'))
            ->withWorkdir(self::WORKDIR);

        foreach ($environment as $variable) {
            if (false === str_contains($variable, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $variable, 2);
            $env = $env->withEnvVariable($name, $value);
        }

        if (null !== $composerAuth) {
            $env = $env->withSecretVariable('COMPOSER_AUTH', $composerAuth);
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

        return $env
            ->withExec([...$this->installCommand(), '--no-scripts', '--no-autoloader', '--no-progress', ...$installFlags])
            ->withDirectory(self::WORKDIR, $sources)
            ->withExec(['composer', 'dump-autoload', '--optimize']);
    }

    /**
     * @return list<string>
     */
    private function installCommand(): array
    {
        return match ($this->dependencies) {
            Dependencies::Locked => ['composer', 'install'],
            Dependencies::Lowest => ['composer', 'update', '--prefer-lowest', '--prefer-stable'],
            Dependencies::Highest => ['composer', 'update'],
        };
    }

    /**
     * @param list<string> $args
     */
    private function phpstanRun(array $args): Container
    {
        $cache = 'dagger-php-phpstan-' . substr(md5($this->projectName), 0, 12);

        return $this->tool(
            "{$this->binDir}/phpstan",
            ['analyse', '--no-progress', ...$args],
            "{$this->phpstanConfig} exists but {$this->binDir}/phpstan does not: require phpstan/phpstan in require-dev.",
        )->withMountedCache('/tmp/phpstan', core()->cacheVolume($cache));
    }

    /**
     * @param list<string> $args
     */
    private function csFixerRun(array $args): Container
    {
        return $this->tool(
            "{$this->binDir}/php-cs-fixer",
            ['fix', '--show-progress=none', '--using-cache=no', ...$args],
            "{$this->csFixerConfig} exists but {$this->binDir}/php-cs-fixer does not: require friendsofphp/php-cs-fixer in require-dev.",
        );
    }

    /**
     * @param list<string> $args
     */
    private function tool(string $binary, array $args, string $missing): Container
    {
        $guard = 'test -x ' . escapeshellarg($binary) . ' || { echo ' . escapeshellarg($missing) . ' >&2; exit 1; }; exec "$@"';

        return $this->env->withExec(['sh', '-c', $guard, 'sh', $binary, ...$args]);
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

        throw new RuntimeException("{$tool} needs {$expected} in {$this->where()}, and none was found.");
    }

    // Path of the project from the directory where the CLI applies a returned Changeset.
    private function changesPrefix(): string
    {
        if ('' === $this->root) {
            return '';
        }

        $root = rtrim($this->root, '/') . '/';
        $cwd = rtrim($this->cwd, '/') . '/';
        if (false === str_starts_with($root, $cwd)) {
            throw new RuntimeException("The project is in {$this->root}: run this function from that directory or one of its parents.");
        }

        return rtrim(substr($root, strlen($cwd)), '/');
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
    private static function found(string $config, array $candidates): string
    {
        return '' !== $config ? $config : 'not configured (no ' . implode(', ', $candidates) . ')';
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
