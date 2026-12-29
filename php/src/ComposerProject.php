<?php

declare(strict_types=1);

namespace DaggerModule;

use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_intersect;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function preg_replace;
use function rtrim;
use function sort;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/** What composer.json and composer.lock say about a project: PHP version, extensions, tools and directories. */
final class ComposerProject
{
    private const VERSIONS = ['8.1', '8.2', '8.3', '8.4', '8.5', '8.6'];
    private const DEFAULT_VERSION = '8.5';

    // Compiled into every official php image from 8.1 to 8.6.
    private const BUILTIN_EXTENSIONS = [
        'core', 'ctype', 'curl', 'date', 'dom', 'fileinfo', 'filter', 'hash', 'iconv', 'json', 'libxml',
        'mysqlnd', 'openssl', 'pcre', 'pdo', 'pdo_sqlite', 'phar', 'posix', 'readline',
        'reflection', 'session', 'simplexml', 'sodium', 'spl', 'sqlite3', 'standard', 'tokenizer', 'xml',
        'xmlreader', 'xmlwriter', 'zlib',
    ];

    /** @var array<mixed> */
    private readonly array $composer;

    /** @var list<array<mixed>> the packages of composer.lock, those of require-dev included */
    private readonly array $locked;

    public function __construct(string $composerJson, string $composerLock)
    {
        $this->composer = self::decode($composerJson);
        $lock = self::decode($composerLock);
        $this->locked = array_values(array_filter(array_merge(self::map($lock, 'packages'), self::map($lock, 'packages-dev')), is_array(...)));
    }

    /**
     * @return array{string, string} the minor version, and why it was chosen
     */
    public function phpVersion(bool $withLock): array
    {
        $platform = self::map($this->composer, 'config')['platform']['php'] ?? null;
        if (true === is_string($platform)) {
            return [implode('.', array_slice(explode('.', "{$platform}.0"), 0, 2)), "config.platform.php is \"{$platform}\""];
        }

        $constraints = ['composer.json' => self::map($this->composer, 'require')['php'] ?? null];
        foreach (true === $withLock ? $this->locked : [] as $package) {
            $constraints[(string) ($package['name'] ?? '')] = self::map($package, 'require')['php'] ?? null;
        }

        $constraints = array_filter($constraints, is_string(...));
        if ([] === $constraints) {
            return [self::DEFAULT_VERSION, 'nothing requires a PHP version'];
        }

        $reason = 'the lowest version the module knows';
        $refusal = '';
        foreach (self::VERSIONS as $version) {
            $package = self::refusing($constraints, $version);
            if (null === $package) {
                return [$version, $reason];
            }

            $refusal = "{$package}, which requires {$constraints[$package]}";
            $reason = "the lowest that fits {$refusal}";
        }

        throw new RuntimeException('No PHP version from ' . self::VERSIONS[0] . ' to ' . self::VERSIONS[array_key_last(self::VERSIONS)] . " fits {$refusal}. Set the version setting.");
    }

    /**
     * @param list<string> $more
     *
     * @return list<string> the extensions to install: those that composer.json and composer.lock require, and more
     */
    public function extensions(array $more): array
    {
        $names = $more;
        foreach ([$this->composer, ['require' => self::map($this->composer, 'require-dev')], ...$this->locked] as $package) {
            foreach (array_keys(self::map($package, 'require')) as $requirement) {
                if (true === str_starts_with((string) $requirement, 'ext-')) {
                    $names[] = substr((string) $requirement, 4);
                }
            }
        }

        $names = array_map(static fn (string $name): string => strtolower(trim($name)), $names);
        $names = array_map(static fn (string $name): string => 'zend-opcache' === $name ? 'opcache' : $name, $names);
        $names = array_values(array_unique(array_filter($names, static fn (string $name): bool => '' !== $name && false === in_array($name, self::BUILTIN_EXTENSIONS, true))));
        sort($names);

        return $names;
    }

    public function requiresPackages(): bool
    {
        $names = array_keys([...self::map($this->composer, 'require'), ...self::map($this->composer, 'require-dev')]);

        return [] !== array_filter($names, static fn (int|string $name): bool => true === str_contains((string) $name, '/'));
    }

    /**
     * @return list<string> the scripts that composer install runs without --no-scripts
     */
    public function installScripts(): array
    {
        return array_values(array_intersect(['post-install-cmd', 'post-update-cmd'], array_keys(self::map($this->composer, 'scripts'))));
    }

    /**
     * @return list<string> the paths of the repositories that are directories of the project
     */
    public function pathRepositories(): array
    {
        $paths = [];
        foreach (self::map($this->composer, 'repositories') as $repository) {
            if (true === is_array($repository) && 'path' === ($repository['type'] ?? null)) {
                $paths[] = preg_replace('{^\./}', '', (string) ($repository['url'] ?? ''));
            }
        }

        return $paths;
    }

    public function name(): string
    {
        $name = $this->composer['name'] ?? '';

        return true === is_string($name) ? $name : '';
    }

    public function vendorDir(): string
    {
        return rtrim(self::map($this->composer, 'config')['vendor-dir'] ?? 'vendor', '/');
    }

    public function binDir(): string
    {
        return rtrim(self::map($this->composer, 'config')['bin-dir'] ?? "{$this->vendorDir()}/bin", '/');
    }

    /**
     * @param array<string, string> $constraints
     *
     * @return string|null the first package that no patch release of this minor version satisfies
     */
    private static function refusing(array $constraints, string $version): ?string
    {
        $parser = new VersionParser();
        foreach ($constraints as $package => $constraint) {
            try {
                $fits = Intervals::haveIntersections($parser->parseConstraints($constraint), $parser->parseConstraints("~{$version}.0"));
            } catch (Throwable) {
                $fits = true;
            }

            if (false === $fits) {
                return $package;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function map(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return true === is_array($value) ? $value : [];
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true);

        return true === is_array($data) ? $data : [];
    }
}
