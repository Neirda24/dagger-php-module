<?php

declare(strict_types=1);

namespace DaggerModule;

use Dagger\Attribute\Check;
use Dagger\Attribute\DaggerFunction;
use Dagger\Attribute\DaggerObject;
use Dagger\Attribute\Doc;
use Dagger\Check as CheckResult;
use Dagger\Clients\Php\Client as PhpModule;
use Dagger\Clients\Php\PhpDependencies;
use Dagger\Directory;
use Dagger\ReturnType;
use Dagger\Workspace;
use RuntimeException;
use Throwable;

use function Dagger\core;
use function json_decode;
use function json_encode;
use function str_contains;
use function version_compare;

#[DaggerObject]
#[Doc('Tests of the php module, run against the fixtures in tests/fixtures')]
final class Tests
{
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
    #[Doc('Every check passes on a library that configures every tool, called from another module')]
    public function libraryPasses(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('library'), tools: ['composer-validate', 'phpunit', 'phpstan', 'cs-fixer']);

        self::assertPasses($php->composerValidate(), 'composer-validate');
        self::assertPasses($php->phpunit(), 'phpunit');
        self::assertPasses($php->phpstan(), 'phpstan');
        self::assertPasses($php->csFixer(), 'cs-fixer');
    }

    #[DaggerFunction, Check]
    #[Doc('A failing test fails the phpunit check, and the phpunitArgs setting reaches PHPUnit')]
    public function failingTestFails(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('failing'));

        self::assertFails($php->phpunit(), 'exit code', 'phpunit');

        $run = $php->container()->withExec(['vendor/bin/phpunit'], expect: ReturnType::FAILURE);
        if (false === str_contains($run->stdout(), 'FAILURES!')) {
            throw new RuntimeException("PHPUnit itself should report the failure, it printed: {$run->stdout()}");
        }

        $filtered = PhpModule::php(ws: $this->ws, source: $this->fixture('failing'), phpunitArgs: ['--filter', 'noTestHasThisName']);
        self::assertPasses($filtered->phpunit(), 'phpunit with the phpunitArgs setting filtering out the failing test');
    }

    #[DaggerFunction, Check]
    #[Doc('A tool without configuration file is skipped')]
    public function skipsUnconfiguredTools(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'));

        self::assertPasses($php->composerValidate(), 'composer-validate');
        self::assertPasses($php->phpunit(), 'phpunit');
        self::assertPasses($php->phpstan(), 'phpstan');
        self::assertPasses($php->csFixer(), 'cs-fixer');
    }

    #[DaggerFunction, Check]
    #[Doc('A check listed in the tools setting fails when its configuration file is missing, an unknown name fails')]
    public function toolsSettingIsStrict(): void
    {
        $php = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), tools: ['phpstan']);

        self::assertFails($php->phpstan(), 'phpstan needs', 'phpstan');
        self::assertPasses($php->phpunit(), 'phpunit');

        $typo = PhpModule::php(ws: $this->ws, source: $this->fixture('minimal'), tools: ['php-stan']);
        self::assertFails($typo->phpunit(), 'Unknown tools setting: php-stan', 'phpunit with a typo in tools');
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
        $show = json_decode($php->container()->withExec(['composer', 'show', 'phpunit/phpunit', '--format=json'])->stdout(), true);
        $installed = $show['versions'][0] ?? throw new RuntimeException('composer show phpunit/phpunit gave no version');

        // composer.lock of the fixture holds 11.5.58; the lowest version without a security advisory is older.
        if (true !== version_compare($installed, '11.5.58', '<')) {
            throw new RuntimeException("LOWEST should install a phpunit/phpunit older than the locked 11.5.58, it installed {$installed}");
        }

        self::assertPasses($php->phpunit(), 'phpunit');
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

    private static function failure(CheckResult $check): ?string
    {
        try {
            return true === $check->pass() ? null : ($check->error()?->message() ?? 'no error message');
        } catch (Throwable $error) {
            return $error->getMessage();
        }
    }
}
