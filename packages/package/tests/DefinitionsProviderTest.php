<?php

declare(strict_types=1);

/**
 * A package may ship a #[Definitions] provider: definitions built from the application's
 * configuration, for ids that only config knows. They load after the attributes,
 * and the application's own definitions still win.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\singleton;

use PHPdot\Package\PackageManager;
use PHPdot\Package\Tests\DefinitionsPackage\Src\Greeters;
use PHPdot\Package\Tests\DefinitionsPackage\Src\MarkedButNoProvider;
use PHPdot\Package\Tests\DiPackage\Src\Greeter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DefinitionsProviderTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/phpdot_definitions_' . uniqid();

        mkdir($this->basePath . '/vendor/composer', 0o755, true);
        mkdir($this->basePath . '/config', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->basePath));
    }

    #[Test]
    public function theProviderBindsOneEntryPerNameItsConfigurationHolds(): void
    {
        $this->greeters(['main' => 'hello', 'reports' => 'good morning', 'audit' => 'hi']);

        $container = $this->rebuilt()->load(new ContainerBuilder(), $this->config())->build();

        self::assertSame('hello', $this->greeting($container->get(Greeter::class)));
        self::assertSame('good morning', $this->greeting($container->get('greeter.reports')));
        self::assertSame('hi', $this->greeting($container->get('greeter.audit')));
        self::assertFalse($container->has('greeter.main'), 'the first name is the class itself, not an id');
    }

    #[Test]
    public function aNameAddedToTheConfigurationIsBoundWithNoRebuild(): void
    {
        $this->greeters(['main' => 'hello']);
        $manager = $this->rebuilt();
        $this->greeters(['main' => 'hello', 'late' => 'later']);

        $container = $manager->load(new ContainerBuilder(), $this->config())->build();

        self::assertSame('later', $this->greeting($container->get('greeter.late')));
    }

    #[Test]
    public function theProviderWinsOverThePackagesAttribute(): void
    {
        $this->greeters(['main' => 'from the provider']);

        $container = $this->rebuilt()->load(new ContainerBuilder(), $this->config())->build();

        self::assertSame('from the provider', $this->greeting($container->get(Greeter::class)));
    }

    #[Test]
    public function aPackageThatShipsADiFileIsRefusedAtRebuild(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Package 'acme/greeters' ships a di.php, which is no longer read");

        $this->rebuilt(withDi: true);
    }

    #[Test]
    public function theApplicationWinsOverTheProvider(): void
    {
        $this->greeters(['main' => 'hello', 'reports' => 'good morning']);

        $builder = $this->rebuilt()->load(new ContainerBuilder(), $this->config());
        $builder->addDefinitions(['greeter.reports' => singleton(static fn(): Greeter => new Greeter('from the app'))]);

        self::assertSame('from the app', $this->greeting($builder->build()->get('greeter.reports')));
    }

    #[Test]
    public function theConfigurationIsBoundAsItself(): void
    {
        $config = $this->config();

        $container = $this->rebuilt()->load(new ContainerBuilder(), $config)->build();

        self::assertSame($config, $container->get(Configuration::class));
    }

    #[Test]
    public function theManifestListsOnlyClassesThatImplementTheContract(): void
    {
        $this->rebuilt();
        $manifest = require $this->basePath . '/vendor/phpdot/manifest.php';
        self::assertIsArray($manifest);
        $providers = array_merge(...array_map(static fn(mixed $package): array => is_array($package) && is_array($package['definitions'] ?? null) ? array_keys($package['definitions']) : [], array_values((array) $manifest['packages'])));

        self::assertContains(Greeters::class, $providers);
        self::assertNotContains(MarkedButNoProvider::class, $providers);
    }

    #[Test]
    public function aProviderGoneSinceTheRebuildIsNamedAtLoad(): void
    {
        $manager = $this->rebuilt();
        $manifest = $this->basePath . '/vendor/phpdot/manifest.php';
        file_put_contents($manifest, str_replace(var_export(Greeters::class, true), "'Acme\\\\Gone'", (string) file_get_contents($manifest)));

        try {
            $manager->load(new ContainerBuilder(), $this->config());
            self::fail('A provider that is gone was skipped silently.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('acme/greeters', $failure->getMessage());
            self::assertStringContainsString('Acme\\Gone', $failure->getMessage());
        }
    }

    private function rebuilt(bool $withDi = false): PackageManager
    {
        $root = $this->basePath . '/vendor/acme/greeters';
        mkdir($root, 0o755, true);
        symlink(__DIR__ . '/DefinitionsPackage/Src', $root . '/Src');
        symlink(__DIR__ . '/DiPackage/Src', $root . '/Greeter');

        if ($withDi) {
            file_put_contents($root . '/di.php', "<?php\n\nreturn [];\n");
        }

        file_put_contents($this->basePath . '/vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => 'acme/greeters',
            'install-path' => '../acme/greeters',
            'require-dev' => ['phpdot/container' => '^0.7'],
            'autoload' => ['psr-4' => [
                'PHPdot\\Package\\Tests\\DefinitionsPackage\\Src\\' => 'Src',
                'PHPdot\\Package\\Tests\\DiPackage\\Src\\' => 'Greeter',
            ]],
        ]]], JSON_THROW_ON_ERROR));

        $manager = new PackageManager($this->basePath);
        $manager->rebuild();

        return $manager;
    }

    /**
     * @param array<string, string> $greeters
     */
    private function greeters(array $greeters): void
    {
        file_put_contents($this->basePath . '/config/greeters.php', '<?php return ' . var_export($greeters, true) . ';');
    }

    private function config(): Configuration
    {
        return new Configuration($this->basePath . '/config');
    }

    private function greeting(mixed $greeter): string
    {
        self::assertInstanceOf(Greeter::class, $greeter);

        return $greeter->greeting;
    }
}
