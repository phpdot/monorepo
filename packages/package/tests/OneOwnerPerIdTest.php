<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Package\Cli\Command\OptimizeClearCommand;
use PHPdot\Package\Cli\Command\OptimizeCommand;
use PHPdot\Package\PackageManager;
use PHPdot\Package\Tests\DiPackage\Src\Greeter;
use PHPdot\Package\Tests\Owners\Base\BaseDiscovery;
use PHPdot\Package\Tests\Owners\Base\BaseMarked;
use PHPdot\Package\Tests\Owners\Base\Marked;
use PHPdot\Package\Tests\Owners\Intruder\IntruderMarked;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

final class OneOwnerPerIdTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/phpdot_owners_' . uniqid();

        mkdir($this->basePath . '/vendor/composer', 0o755, true);
        mkdir($this->basePath . '/config', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->basePath));
    }

    #[Test]
    public function aProviderReplacesAnIdOnlyByDeclaringItOverAPackageItRequires(): void
    {
        $container = $this->loaded(['acme/base' => [], 'acme/a-replacer' => ['acme/base']]);

        self::assertSame('from the replacer', $this->greeting($container, 'shared'), 'the replacer runs after base, though its name sorts first');
    }

    #[Test]
    public function twoPackagesDefiningOneIdStopTheLoadNamingBoth(): void
    {
        try {
            $this->loaded(['acme/base' => [], 'acme/intruder' => []]);
            self::fail('Two packages defined one id and the later one won silently.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString("'acme/base' and 'acme/intruder' both define 'shared'", $failure->getMessage());
        }
    }

    #[Test]
    public function aReplaceOverAPackageItDoesNotRequireStopsTheLoad(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Package 'acme/replacer' declares it replaces 'shared', which no package it requires defines.");

        $this->loaded(['acme/base' => [], 'acme/replacer' => []]);
    }

    #[Test]
    public function aProviderReadsTheConfigurationContractAndWhatOptimizeCached(): void
    {
        $manager = $this->rebuilt(['acme/base' => []]);
        self::assertSame('scanned', $this->greeting($this->built($manager), 'base.cached'));

        $manager->cache('greetings', ['hello']);
        $container = $this->built($manager);

        self::assertSame('cached', $this->greeting($container, 'base.cached'));
        self::assertSame('testing', $this->greeting($container, 'base.environment'));
        self::assertInstanceOf(Configuration::class, $container->get(ConfigurationInterface::class));
    }

    #[Test]
    public function aPackageFindsTheClassesOtherPackagesMarkForIt(): void
    {
        $manifest = $this->rebuilt(['acme/intruder' => [], 'acme/base' => []])->loadedManifest();

        self::assertSame([BaseMarked::class, IntruderMarked::class], $manifest->attributed(Marked::class), 'in package-name order');
        self::assertSame([], $manifest->attributed(Test::class));
    }

    #[Test]
    public function theManifestListsWhatOptimizeRuns(): void
    {
        $discoveries = $this->rebuilt(['acme/base' => []])->discoveries();

        self::assertCount(1, $discoveries);
        self::assertInstanceOf(BaseDiscovery::class, $discoveries[0]);
    }

    #[Test]
    public function twoDiscoveriesNeverShareAName(): void
    {
        $manager = $this->rebuilt(['acme/intruder' => [], 'acme/base' => []]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Two discoveries keep their result under 'base.greetings'");

        $manager->discoveries();
    }

    #[Test]
    public function optimizeKeepsOneFilePerDiscoveryAndClearRemovesThem(): void
    {
        $manager = $this->rebuilt(['acme/base' => []]);
        $manager->cache('left.over', ['stale']);
        $config = new Configuration($this->basePath . '/config', 'testing');

        new CommandTester(new OptimizeCommand($manager, $config))->execute([]);

        self::assertSame($this->basePath . '/vendor/phpdot/optimized', $manager->cachePath(), 'never vendor/phpdot/cache, where phpdot/cache itself is installed');

        self::assertSame([$manager->cachePath() . '/base.greetings.php'], glob($manager->cachePath() . '/*.php'));
        self::assertSame(['found by Base'], $manager->cached('base.greetings'));

        new CommandTester(new OptimizeClearCommand($manager))->execute([]);

        self::assertSame([], glob($manager->cachePath() . '/*.php'));
    }

    #[Test]
    public function aBrokenKeptFileNamesTheWayOutThatNeedsNoConsole(): void
    {
        $manager = $this->rebuilt(['acme/base' => []]);
        $manager->cache('greetings', ['hello']);
        file_put_contents($manager->cachePath() . '/greetings.php', "<?php\n\nreturn ['half");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be read: run vendor/bin/package optimize:clear');

        $manager->cached('greetings');
    }

    #[Test]
    public function aDiscoverysNameNeverLeavesTheFolder(): void
    {
        $manager = $this->rebuilt(['acme/base' => []]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("'../outside' must be letters");

        $manager->cache('../outside', ['escaped']);
    }

    #[Test]
    public function aListedDiscoveryThatIsGoneStopsOptimize(): void
    {
        $manager = $this->rebuilt(['acme/base' => []]);
        $manifest = require $this->basePath . '/vendor/phpdot/manifest.php';
        self::assertIsArray($manifest);
        $packages = $manifest['packages'] ?? null;
        self::assertIsArray($packages);
        $base = $packages['acme/base'] ?? null;
        self::assertIsArray($base);
        $base['discoveries'] = [...(is_array($base['discoveries'] ?? null) ? $base['discoveries'] : []), 'Acme\\GoneDiscovery'];
        $packages['acme/base'] = $base;
        $manifest['packages'] = $packages;
        file_put_contents($this->basePath . '/vendor/phpdot/manifest.php', '<?php return ' . var_export($manifest, true) . ';');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("'Acme\\GoneDiscovery', which is gone");

        $manager->discoveries();
    }

    #[Test]
    public function everyRebuildClearsWhatOptimizeCached(): void
    {
        $manager = $this->rebuilt(['acme/base' => []]);
        $manager->cache('greetings', ['hello']);

        $manager->rebuild();

        self::assertNull($manager->cached('greetings'));
    }

    /**
     * @param array<string, list<string>> $packages Name => the packages it requires
     */
    private function loaded(array $packages): ContainerInterface
    {
        return $this->built($this->rebuilt($packages));
    }

    private function built(PackageManager $manager): ContainerInterface
    {
        return $manager->load(new ContainerBuilder(), new Configuration($this->basePath . '/config', 'testing'))->build();
    }

    /**
     * @param array<string, list<string>> $packages Name => the packages it requires
     */
    private function rebuilt(array $packages): PackageManager
    {
        $folders = ['acme/base' => 'Base', 'acme/a-replacer' => 'Replacer', 'acme/replacer' => 'Replacer', 'acme/intruder' => 'Intruder'];
        $installed = [];

        foreach ($packages as $name => $requires) {
            $folder = $folders[$name];
            $root = $this->basePath . '/vendor/' . $name;
            mkdir($root, 0o755, true);
            symlink(__DIR__ . '/Owners/' . $folder, $root . '/Src');

            $installed[] = [
                'name' => $name,
                'install-path' => '../' . $name,
                'require' => array_fill_keys($requires, '*'),
                'require-dev' => ['phpdot/container' => '^0.7'],
                'autoload' => ['psr-4' => ['PHPdot\\Package\\Tests\\Owners\\' . $folder . '\\' => 'Src']],
            ];
        }

        file_put_contents($this->basePath . '/vendor/composer/installed.json', json_encode(['packages' => $installed], JSON_THROW_ON_ERROR));

        $manager = new PackageManager($this->basePath);
        $manager->rebuild();

        return $manager;
    }

    private function greeting(ContainerInterface $container, string $id): string
    {
        $greeter = $container->get($id);
        self::assertInstanceOf(Greeter::class, $greeter);

        return $greeter->greeting;
    }
}
