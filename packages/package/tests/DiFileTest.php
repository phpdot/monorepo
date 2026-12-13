<?php

declare(strict_types=1);

/**
 * A package may ship a di.php at its root: definitions an attribute cannot express. They load
 * after the generated attribute definitions and before the application's own, in package-name
 * order, and a broken file is caught when the manifest is rebuilt — never at boot.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests;

use ArrayObject;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;

use function PHPdot\Container\singleton;

use PHPdot\Package\Cli\Command\ListCommand;
use PHPdot\Package\Cli\Command\ShowCommand;
use PHPdot\Package\PackageManager;
use PHPdot\Package\Tests\DiPackage\Src\Greeter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

final class DiFileTest extends TestCase
{
    private string $basePath;

    /** @var list<array<string, mixed>> */
    private array $installed = [];

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/phpdot_di_' . uniqid();

        mkdir($this->basePath . '/vendor/composer', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->basePath));
    }

    #[Test]
    public function aPackageWithoutTheFileContributesNothingAndIsNoError(): void
    {
        $this->package('acme/plain', null);

        $manager = $this->rebuilt();

        self::assertNull($manager->manifest()?->packages['acme/plain'] ?? null);
        self::assertSame([], $manager->load(new ContainerBuilder(), $this->config())->build()->has('acme.plain') ? ['bound'] : []);
    }

    #[Test]
    public function itsDefinitionsAreLoadedIntoTheContainer(): void
    {
        $this->package('acme/beta', "return ['acme.beta' => singleton(static fn(): ArrayObject => new ArrayObject(['beta']))];");

        $container = $this->rebuilt()->load(new ContainerBuilder(), $this->config())->build();

        self::assertSame(['beta'], $this->resolved($container->get('acme.beta')));
    }

    #[Test]
    public function theyWinOverThePackagesOwnAttributeDefinitions(): void
    {
        $this->fixturePackage();

        $container = $this->rebuilt()->load(new ContainerBuilder(), $this->config())->build();
        $greeter = $container->get(Greeter::class);

        self::assertInstanceOf(Greeter::class, $greeter);
        self::assertSame('from di.php', $greeter->greeting);
    }

    #[Test]
    public function theApplicationWinsOverAPackage(): void
    {
        $this->fixturePackage();

        $builder = $this->rebuilt()->load(new ContainerBuilder(), $this->config());
        $builder->addDefinitions([Greeter::class => singleton(static fn(): Greeter => new Greeter('from the app'))]);
        $greeter = $builder->build()->get(Greeter::class);

        self::assertInstanceOf(Greeter::class, $greeter);
        self::assertSame('from the app', $greeter->greeting);
    }

    #[Test]
    public function twoPackagesDefiningOneIdStopTheLoadNamingBoth(): void
    {
        $this->package('acme/zulu', "return ['shared' => singleton(static fn(): ArrayObject => new ArrayObject(['zulu']))];");
        $this->package('acme/alpha', "return ['shared' => singleton(static fn(): ArrayObject => new ArrayObject(['alpha']))];");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Packages 'acme/alpha' and 'acme/zulu' both define 'shared'.");

        $this->rebuilt()->load(new ContainerBuilder(), $this->config());
    }

    #[Test]
    public function aFileThatDoesNotReturnAnArrayFailsTheRebuildNamingThePackageAndThePath(): void
    {
        $this->package('acme/broken', "return 'not definitions';");

        try {
            $this->rebuilt();
            self::fail('A di.php that returns no array was accepted.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('acme/broken', $failure->getMessage());
            self::assertStringContainsString('vendor/acme/broken/di.php', $failure->getMessage());
        }
    }

    #[Test]
    public function aFileThatThrowsFailsTheRebuildNamingThePackage(): void
    {
        $this->package('acme/throws', "throw new \\LogicException('no such constant');");

        try {
            $this->rebuilt();
            self::fail('A di.php that throws was accepted.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('acme/throws', $failure->getMessage());
            self::assertStringContainsString('no such constant', $failure->getMessage());
            self::assertInstanceOf(\LogicException::class, $failure->getPrevious());
        }
    }

    #[Test]
    public function aPackageThatDoesNotKnowTheContainerIsNeverLoaded(): void
    {
        $this->package('acme/standalone', "return ['acme.standalone' => singleton(static fn(): ArrayObject => new ArrayObject())];", container: false);

        $manager = $this->rebuilt();

        self::assertFalse($manager->load(new ContainerBuilder(), $this->config())->build()->has('acme.standalone'));
    }

    #[Test]
    public function anExcludedPackageIsNeverLoaded(): void
    {
        $this->package('acme/excluded', "return ['acme.excluded' => singleton(static fn(): ArrayObject => new ArrayObject())];");
        file_put_contents($this->basePath . '/composer.json', json_encode(['extra' => ['phpdot' => ['exclude' => ['acme/excluded']]]], JSON_THROW_ON_ERROR));

        self::assertFalse($this->rebuilt()->load(new ContainerBuilder(), $this->config())->build()->has('acme.excluded'));
    }

    #[Test]
    public function aDefinitionNamingAMissingClassFailsWhenResolvedNotAtBoot(): void
    {
        $this->package('acme/dangling', "return ['acme.dangling' => singleton(static fn(): object => new \\Acme\\NoSuchClass())];");

        $container = $this->rebuilt()->load(new ContainerBuilder(), $this->config())->build();

        $this->expectException(Throwable::class);

        $container->get('acme.dangling');
    }

    #[Test]
    public function theManifestKeepsThePathRelativeSoAnAppMayMoveAfterItIsBuilt(): void
    {
        $this->package('acme/beta', "return ['acme.beta' => singleton(static fn(): ArrayObject => new ArrayObject(['beta']))];");
        $this->rebuilt();

        self::assertStringNotContainsString($this->basePath, (string) file_get_contents($this->basePath . '/vendor/phpdot/manifest.php'));

        $moved = $this->basePath . '_moved';
        rename($this->basePath, $moved);
        $this->basePath = $moved;

        $container = new PackageManager($moved)->load(new ContainerBuilder(), $this->config())->build();

        self::assertSame(['beta'], $this->resolved($container->get('acme.beta')));
    }

    #[Test]
    public function aFileThatVanishedSinceTheRebuildIsNamedAtLoad(): void
    {
        $this->package('acme/beta', "return ['acme.beta' => singleton(static fn(): ArrayObject => new ArrayObject())];");
        $manager = $this->rebuilt();
        unlink($this->basePath . '/vendor/acme/beta/di.php');

        try {
            $manager->load(new ContainerBuilder(), $this->config());
            self::fail('A missing di.php was skipped silently.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('acme/beta', $failure->getMessage());
        }
    }

    #[Test]
    public function theCommandsShowWhichPackagesShipDefinitionsAndWhatTheyBind(): void
    {
        $this->fixturePackage();
        $this->package('acme/beta', "return ['acme.beta' => singleton(static fn(): ArrayObject => new ArrayObject())];");
        $manager = $this->rebuilt();

        $list = new CommandTester(new ListCommand($manager));
        $list->execute([]);

        self::assertMatchesRegularExpression('/Package\s+\|\s+Services\s+\|\s+Configs\s+\|\s+Bindings\s+\|\s+di/', $list->getDisplay());
        self::assertMatchesRegularExpression('/acme\/alpha\s+\|\s+1\s+\|\s+0\s+\|\s+0\s+\|\s+2/', $list->getDisplay());
        self::assertMatchesRegularExpression('/acme\/beta\s+\|\s+0\s+\|\s+0\s+\|\s+0\s+\|\s+1/', $list->getDisplay());

        $show = new CommandTester(new ShowCommand($manager));
        $show->execute(['package' => 'acme/alpha']);

        self::assertStringContainsString('Definitions', $show->getDisplay());
        self::assertStringContainsString('fixture.name', $show->getDisplay());
        self::assertStringContainsString(Greeter::class, $show->getDisplay());
    }

    #[Test]
    public function theShowCommandSaysWhenAPackageShipsNone(): void
    {
        $this->fixturePackage(withDi: false);
        $show = new CommandTester(new ShowCommand($this->rebuilt()));
        $show->execute(['package' => 'acme/alpha']);

        self::assertStringContainsString('di.php: absent', $show->getDisplay());
    }

    private function rebuilt(): PackageManager
    {
        file_put_contents(
            $this->basePath . '/vendor/composer/installed.json',
            json_encode(['packages' => $this->installed], JSON_THROW_ON_ERROR),
        );

        $manager = new PackageManager($this->basePath);
        $manager->rebuild();

        return $manager;
    }

    private function package(string $name, string|null $di, bool $container = true): void
    {
        $root = $this->basePath . '/vendor/' . $name;
        mkdir($root, 0o755, true);

        if ($di !== null) {
            file_put_contents($root . '/di.php', "<?php\n\ndeclare(strict_types=1);\n\nuse function PHPdot\\Container\\singleton;\n\n" . $di . "\n");
        }

        $this->installed[] = [
            'name' => $name,
            'install-path' => '../' . $name,
            'require-dev' => $container ? ['phpdot/container' => '^0.7'] : [],
            'autoload' => ['psr-4' => []],
        ];
    }

    private function fixturePackage(bool $withDi = true): void
    {
        $root = $this->basePath . '/vendor/acme/alpha';
        mkdir($root, 0o755, true);
        symlink(__DIR__ . '/DiPackage/Src', $root . '/Src');

        if ($withDi) {
            copy(__DIR__ . '/DiPackage/di.php', $root . '/di.php');
        }

        $this->installed[] = [
            'name' => 'acme/alpha',
            'install-path' => '../acme/alpha',
            'require-dev' => ['phpdot/container' => '^0.7'],
            'autoload' => ['psr-4' => ['PHPdot\\Package\\Tests\\DiPackage\\Src\\' => 'Src']],
        ];
    }

    /**
     * @return array<mixed>
     */
    private function resolved(mixed $service): array
    {
        self::assertInstanceOf(ArrayObject::class, $service);

        return $service->getArrayCopy();
    }

    private function config(): Configuration
    {
        if (!is_dir($this->basePath . '/config')) {
            mkdir($this->basePath . '/config', 0o755, true);
        }

        return new Configuration($this->basePath . '/config');
    }
}
