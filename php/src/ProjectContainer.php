<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\CacheSharingMode;
use Dagger\Container;
use Dagger\Directory;
use GraphQL\Exception\QueryError;
use InvalidArgumentException;

use function array_map;
use function array_pad;
use function bin2hex;
use function escapeshellarg;
use function explode;
use function hash;
use function implode;
use function preg_split;
use function random_bytes;
use function str_contains;
use function strtolower;
use function trim;

use function Dagger\core;

/** The layers of the project container, from the one that changes least to the one that changes most. */
final class ProjectContainer
{
    public const WORKDIR = '/app';
    public const COMPOSER = '/usr/local/bin/composer';
    /** The directory of each tool that has a cache. */
    public const CACHES = ['phpstan' => '/tmp/phpstan', 'cs-fixer' => '/tmp/php-cs-fixer'];

    private const COMPOSER_IMAGE = 'composer:2';
    private const COMPOSER_HOME = '/composer';
    private const EXTENSION_INSTALLER_IMAGE = 'mlocati/php-extension-installer:2';
    private const SAVED_CACHE = '/tmp/dagger-php-cache';
    private const RESTORE_CACHE = 'if [ -d "$1" ] && [ -z "$(ls -A "$2")" ]; then cp -R "$1/." "$2"; fi';
    private const INI_DIR = '/etc/dagger-php';
    // Downloads the binary of the mago package with a vendor-only autoloader, as the root autoload paths come with the sources.
    private const MAGO_DOWNLOAD = <<<'SH'
        test -x "$1" || exit 0
        php -r '$c = json_decode(file_get_contents("composer.json")); unset($c->autoload, $c->{"autoload-dev"}); echo json_encode($c);' >/tmp/dagger-php-mago.json
        COMPOSER=/tmp/dagger-php-mago.json composer dump-autoload --no-scripts --no-plugins && "$1" --version || true
        SH;

    /**
     * @param list<string> $packages
     * @param list<string> $extensions
     * @param list<string> $ini
     */
    public static function withPhp(Container $env, array $packages, array $extensions, array $ini): Container
    {
        $packages = implode(' ', array_map(escapeshellarg(...), ['git', 'unzip', ...$packages]));
        $env = $env->withExec(['sh', '-c', <<<SH
            set -eu
            if command -v apt-get >/dev/null 2>&1; then
              apt-get update -qq
              DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends {$packages} >/dev/null
              rm -rf /var/lib/apt/lists/*
            elif command -v apk >/dev/null 2>&1; then
              apk add --no-cache {$packages} >/dev/null
            fi
            SH]);

        if ([] !== $extensions) {
            $installer = core()->container()->from(self::EXTENSION_INSTALLER_IMAGE)->file('/usr/bin/install-php-extensions');
            $env = $env->withFile('/usr/local/bin/install-php-extensions', $installer)->withExec(['install-php-extensions', ...$extensions]);
        }

        return $env
            ->withFile(self::COMPOSER, core()->container()->from(self::COMPOSER_IMAGE)->file('/usr/bin/composer'))
            ->withNewFile(self::INI_DIR . '/zz-dagger-php.ini', implode("\n", ['memory_limit=-1', ...$ini]) . "\n")
            ->withEnvVariable('PHP_INI_SCAN_DIR', ':' . self::INI_DIR)
            ->withEnvVariable('COMPOSER_ALLOW_SUPERUSER', '1')
            ->withEnvVariable('COMPOSER_NO_INTERACTION', '1')
            ->withEnvVariable('COMPOSER_CACHE_DIR', '/composer-cache')
            ->withEnvVariable('COMPOSER_HOME', self::COMPOSER_HOME)
            ->withEnvVariable('PHP_CS_FIXER_IGNORE_ENV', '1')
            ->withMountedCache('/composer-cache', core()->cacheVolume('dagger-php-composer', mergeable: true))
            ->withWorkdir(self::WORKDIR);
    }

    /**
     * @param list<string> $variables
     */
    public static function withEnvironment(Container $env, array $variables): Container
    {
        foreach ($variables as $variable) {
            if (false === str_contains($variable, '=')) {
                throw new InvalidArgumentException("The environment setting expects KEY=VALUE, got \"{$variable}\".");
            }

            [$name, $value] = explode('=', $variable, 2);
            $env = $env->withEnvVariable($name, $value);
        }

        return $env;
    }

    /**
     * @param list<string> $packages
     */
    public static function withGlobalPackages(Container $env, array $packages): Container
    {
        if ([] === $packages) {
            return $env;
        }

        $requires = [];
        foreach ($packages as $package) {
            [$name, $constraint] = array_pad(preg_split('/[:=\s]+/', trim($package), 2), 2, '*');
            $env = $env->withExec(['composer', 'global', 'config', '--no-plugins', 'allow-plugins.' . strtolower($name), 'true']);
            $requires[] = "{$name}:{$constraint}";
        }

        return $env->withExec(['composer', 'global', 'require', '--no-progress', ...$requires]);
    }

    /**
     * @param bool         $locked whether composer.lock decides the versions
     * @param list<string> $flags
     */
    public static function withDependencies(
        Container $env,
        Directory $project,
        ComposerProject $composer,
        Dependencies $dependencies,
        ?Stability $minimumStability,
        bool $locked,
        array $flags,
        bool $mago,
    ): Container {
        // Only what Composer reads, so that a change to the sources does not run the install again.
        $env = $env->withDirectory(self::WORKDIR, $project->filter(include: ['composer.json', 'composer.lock', 'auth.json', ...$composer->pathRepositories()]));
        if (null !== $minimumStability) {
            $env = $env->withExec(['composer', 'config', 'minimum-stability', $minimumStability->value]);
        }

        $flags = ['--no-scripts', '--no-progress', ...$flags];
        // The versions Composer picks now are in the cache key of the install, so that a new release runs it again.
        $versions = true === $locked ? 'composer.lock' : self::resolve($env, [...$dependencies->update(), '--no-install', ...$flags]);
        $env = $env
            ->withEnvVariable('DAGGER_PHP_VERSIONS', $versions)
            ->withExec([...$dependencies->install(), '--no-autoloader', ...$flags])
            ->withoutEnvVariable('DAGGER_PHP_VERSIONS');
        if (true === $mago) {
            $env = $env->withExec(['sh', '-c', self::MAGO_DOWNLOAD, 'sh', "{$composer->binDir()}/mago"]);
        }

        return $env->withDirectory(self::WORKDIR, $project)->withExec(['composer', 'dump-autoload', '--optimize']);
    }

    /**
     * @param list<string> $setup
     */
    public static function withProjectTools(Container $env, ComposerProject $composer, array $setup): Container
    {
        // The tools of the project come first, then those of globalPackages, then those of the image.
        $path = self::WORKDIR . "/{$composer->binDir()}:" . self::COMPOSER_HOME . '/vendor/bin:${PATH}';
        $env = $env->withEnvVariable('PATH', $path, expand: true);
        foreach ($setup as $command) {
            $env = $env->withExec(['sh', '-c', $command]);
        }

        return $env;
    }

    /** Locked, as two PHPStan runs on one cache fail at random, mounted for its tool only, as the others would wait for the lock, and filled from the saved cache while it is empty. */
    public static function withCache(Container $env, string $tool, string $name, ?Directory $saved): Container
    {
        $path = self::CACHES[$tool];
        $env = $env->withMountedCache($path, core()->cacheVolume("dagger-php-{$name}"), sharing: CacheSharingMode::LOCKED);
        if (null === $saved) {
            return $env;
        }

        return $env
            ->withMountedDirectory(self::SAVED_CACHE, $saved->filter(include: ["{$name}/**"]))
            ->withExec(['sh', '-c', self::RESTORE_CACHE, 'sh', self::SAVED_CACHE . "/{$name}", $path])
            ->withoutMount(self::SAVED_CACHE);
    }

    /**
     * @param array<string, string> $names the name of the cache of each tool
     */
    public static function savedCaches(Container $env, array $names, ?Directory $saved): Directory
    {
        // A volume changes without the engine knowing.
        $env = $env->withEnvVariable('DAGGER_PHP_SAVED_AT', bin2hex(random_bytes(8)));
        // The directory keeps itself out of Git.
        $caches = core()->directory()->withNewFile('.gitignore', "*\n");
        foreach ($names as $tool => $name) {
            $caches = $caches->withDirectory($name, self::withCache($env, $tool, $name, $saved)
                ->withExec(['cp', '-R', self::CACHES[$tool] . '/.', self::SAVED_CACHE])
                ->directory(self::SAVED_CACHE));
        }

        return $caches;
    }

    /**
     * @param list<string> $update
     */
    private static function resolve(Container $env, array $update): string
    {
        try {
            $lock = $env->withEnvVariable('DAGGER_PHP_RESOLVED_AT', bin2hex(random_bytes(8)))->withExec($update)->file('composer.lock')->contents();
        } catch (QueryError) {
            // The install then fails with Composer's own message.
            return 'unresolved';
        }

        return hash('sha256', $lock);
    }
}
