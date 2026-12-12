<?php

declare(strict_types=1);

namespace DaggerModule;

use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function rtrim;
use function sort;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/** PHP version, extensions and tools of a project, read from its composer.json and composer.lock. */
final class ComposerProject
{
    public const KNOWN_VERSIONS = ['8.1', '8.2', '8.3', '8.4', '8.5', '8.6'];
    public const DEFAULT_VERSION = '8.5';

    // Compiled into every official php image from 8.1 to 8.6.
    private const BUILTIN_EXTENSIONS = [
        'core', 'ctype', 'curl', 'date', 'dom', 'fileinfo', 'filter', 'hash', 'iconv', 'json', 'libxml',
        'mysqlnd', 'openssl', 'pcre', 'pdo', 'pdo_sqlite', 'phar', 'posix', 'readline',
        'reflection', 'session', 'simplexml', 'sodium', 'spl', 'sqlite3', 'standard', 'tokenizer', 'xml',
        'xmlreader', 'xmlwriter', 'zlib',
    ];

    /**
     * @param array<mixed>      $composer
     * @param array<mixed>|null $lock
     * @param bool              $lockSetsVersion whether the PHP requirements of the locked packages count
     */
    public function __construct(
        private readonly array $composer,
        private readonly ?array $lock,
        private readonly bool $lockSetsVersion = true,
    ) {
    }

    /**
     * @return array{string, string} the minor version, and why it was chosen
     */
    public function phpVersion(): array
    {
        $platform = $this->composer['config']['platform']['php'] ?? null;
        if (true === is_string($platform)) {
            return [self::minor($platform), "config.platform.php is \"{$platform}\""];
        }

        $require = $this->composer['require']['php'] ?? null;
        $own = true === is_string($require) ? ['composer.json' => $require] : [];
        $locked = true === $this->lockSetsVersion ? $this->lockedConstraints() : [];
        if ([] === $own && [] === $locked) {
            return [self::DEFAULT_VERSION, 'no PHP requirement in composer.json or composer.lock'];
        }

        $version = self::lowest(array_merge($own, $locked));
        if (null === $version) {
            $known = self::KNOWN_VERSIONS[0] . ' to ' . self::KNOWN_VERSIONS[count(self::KNOWN_VERSIONS) - 1];
            $by = [] === $own ? 'the packages of composer.lock' : "require.php \"{$require}\"" . ([] === $locked ? '' : ' and the packages of composer.lock');

            throw new RuntimeException("No PHP version from {$known} satisfies {$by}. Set the version setting.");
        }

        if ([] === $own) {
            return [$version, 'lowest version the packages of composer.lock allow'];
        }

        $reason = "lowest version allowed by require.php \"{$require}\"";
        $byRequire = self::lowest($own);
        if (null === $byRequire || $byRequire === $version) {
            return [$version, $reason];
        }

        foreach ($locked as $package => $constraint) {
            if (false === self::satisfies($byRequire, $constraint)) {
                return [$version, "{$reason} and by {$package} (\"{$constraint}\") in composer.lock"];
            }
        }

        return [$version, $reason];
    }

    /**
     * @return list<string> the extensions that composer.json and the locked packages require and the php image lacks
     */
    public function extensions(): array
    {
        $requires = [$this->composer['require'] ?? [], $this->composer['require-dev'] ?? []];
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $this->lock[$section] ?? [];
            foreach (true === is_array($packages) ? $packages : [] as $package) {
                $requires[] = true === is_array($package) ? $package['require'] ?? [] : [];
            }
        }

        $names = [];
        foreach ($requires as $require) {
            foreach (array_keys(true === is_array($require) ? $require : []) as $package) {
                if (true === str_starts_with((string) $package, 'ext-')) {
                    $names[] = substr((string) $package, 4);
                }
            }
        }

        return self::installable($names);
    }

    public function hasPathRepositories(): bool
    {
        $repositories = $this->composer['repositories'] ?? [];
        foreach (true === is_array($repositories) ? $repositories : [] as $repository) {
            if (true === is_array($repository) && 'path' === ($repository['type'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $packages
     *
     * @return list<string> those of the packages that require or require-dev of composer.json lists
     */
    public function required(array $packages): array
    {
        $required = [];
        foreach (['require', 'require-dev'] as $section) {
            $require = $this->composer[$section] ?? [];
            foreach (array_keys(true === is_array($require) ? $require : []) as $package) {
                $required[] = strtolower((string) $package);
            }
        }

        return array_values(array_intersect($packages, $required));
    }

    public function binDir(): string
    {
        $binDir = $this->composer['config']['bin-dir'] ?? null;

        return true === is_string($binDir) ? rtrim($binDir, '/') : $this->vendorDir() . '/bin';
    }

    public function vendorDir(): string
    {
        $vendorDir = $this->composer['config']['vendor-dir'] ?? null;

        return true === is_string($vendorDir) ? rtrim($vendorDir, '/') : 'vendor';
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> lowercase, deduplicated, sorted, without the extensions every php image has
     */
    public static function installable(array $names): array
    {
        $names = array_map(static fn (string $name): string => self::extensionName(strtolower(trim($name))), $names);
        $names = array_filter(
            $names,
            static fn (string $name): bool => '' !== $name && false === in_array($name, self::BUILTIN_EXTENSIONS, true),
        );
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * @return array<string, string> the PHP constraint of each locked package, by package name
     */
    private function lockedConstraints(): array
    {
        if (null === $this->lock) {
            return [];
        }

        $constraints = [];
        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $this->lock[$section] ?? [];
            if (false === is_array($packages)) {
                continue;
            }

            foreach ($packages as $package) {
                $name = $package['name'] ?? null;
                $php = $package['require']['php'] ?? null;
                if (false === is_string($name) || false === is_string($php)) {
                    continue;
                }

                $constraints[$name] = $php;
            }
        }

        return $constraints;
    }

    /**
     * @param array<string, string> $constraints
     */
    private static function lowest(array $constraints): ?string
    {
        foreach (self::KNOWN_VERSIONS as $minor) {
            foreach ($constraints as $constraint) {
                if (false === self::satisfies($minor, $constraint)) {
                    continue 2;
                }
            }

            return $minor;
        }

        return null;
    }

    // A minor version satisfies a constraint when one of its patch releases does.
    private static function satisfies(string $minor, string $constraint): bool
    {
        $parser = new VersionParser();

        try {
            return Intervals::haveIntersections($parser->parseConstraints($constraint), $parser->parseConstraints("~{$minor}.0"));
        } catch (Throwable) {
            return true;
        }
    }

    private static function extensionName(string $name): string
    {
        return 'zend-opcache' === $name ? 'opcache' : $name;
    }

    private static function minor(string $version): string
    {
        $parts = explode('.', $version);

        return "{$parts[0]}." . ($parts[1] ?? '0');
    }
}
