<?php

declare(strict_types=1);

/**
 * Nothing is wired by chance: a binding without a scope and an id two packages bind stop the build, and a package's
 * server listeners reach the server through the generated definitions.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests;

use Composer\Autoload\ClassLoader;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Server\ServerListenersInterface;
use PHPdot\Package\PackageManager;
use PHPdot\Package\Tests\NoSilentWiring\Abstracted\Abstracted;
use PHPdot\Package\Tests\NoSilentWiring\Alpha\AlphaShared;
use PHPdot\Package\Tests\NoSilentWiring\Deaf\Deaf;
use PHPdot\Package\Tests\NoSilentWiring\Listeners\OnExit;
use PHPdot\Package\Tests\NoSilentWiring\Listeners\OnStart;
use PHPdot\Package\Tests\NoSilentWiring\Unscoped\Unscoped;
use PHPdot\Package\Tests\NoSilentWiring\Zulu\ZuluShared;
use PHPdot\Server\Event\WorkerExiting;
use PHPdot\Server\Event\WorkerStarted;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class NoSilentWiringTest extends TestCase
{
    private string $basePath;

    /**
     * @var list<array<string, mixed>>
     */
    private array $installed = [];

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/phpdot_wiring_' . uniqid();

        mkdir($this->basePath . '/vendor/composer', 0o755, true);
        mkdir($this->basePath . '/config', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->basePath));
    }

    #[Test]
    public function aBindingWithoutAScopeStopsTheBuildNamingTheClass(): void
    {
        $this->package('acme/unscoped', 'Unscoped');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Unscoped::class . ' binds ' . NoSilentWiring\Contract\SharedInterface::class . ' but has no scope attribute');

        $this->rebuilt();
    }

    #[Test]
    public function twoPackagesBindingOneIdStopTheBuildNamingBoth(): void
    {
        $this->package('acme/zulu', 'Zulu');
        $this->package('acme/alpha', 'Alpha');

        try {
            $this->rebuilt();
            self::fail('Two packages binding one id were accepted.');
        } catch (RuntimeException $refused) {
            self::assertStringContainsString(AlphaShared::class . ' (acme/alpha)', $refused->getMessage());
            self::assertStringContainsString(ZuluShared::class . ' (acme/zulu)', $refused->getMessage());
        }

        self::assertFileDoesNotExist($this->basePath . '/vendor/phpdot/definitions.php', 'nothing was written');
    }

    #[Test]
    public function aPackagesListenersReachTheServerByTheEventEachAnswers(): void
    {
        $this->package('acme/listeners', 'Listeners');

        $manager = $this->rebuilt();
        $listeners = $manager->load(new ContainerBuilder(), new Configuration($this->basePath . '/config'))->build()->get(ServerListenersInterface::class);

        self::assertInstanceOf(ServerListenersInterface::class, $listeners);
        self::assertSame([WorkerExiting::class => [OnExit::class], WorkerStarted::class => [OnStart::class]], $listeners->routes());
    }

    #[Test]
    public function withNoListenersTheServerIsGivenNone(): void
    {
        $listeners = $this->rebuilt()->load(new ContainerBuilder(), new Configuration($this->basePath . '/config'))->build()->get(ServerListenersInterface::class);

        self::assertInstanceOf(ServerListenersInterface::class, $listeners);
        self::assertSame([], $listeners->routes());
    }

    #[Test]
    public function aListenerThatNamesNoEventStopsTheBuild(): void
    {
        $this->package('acme/deaf', 'Deaf');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Deaf::class . ' is a #[ServerListener] without __invoke(SomeLifecycleEvent $event).');

        $this->rebuilt();
    }

    #[Test]
    public function aListenerThatCannotBeBuiltStopsTheBuild(): void
    {
        $this->package('acme/abstracted', 'Abstracted');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Abstracted::class . ' is a #[ServerListener] but cannot be built: a listener is a concrete class.');

        $this->rebuilt();
    }

    #[Test]
    public function withoutTheServerInstalledAPackagesListenersAreLeftOutAndTheBuildGoesOn(): void
    {
        $this->package('acme/listeners', 'Listeners');
        file_put_contents($this->basePath . '/vendor/composer/installed.json', json_encode(['packages' => $this->installed], JSON_THROW_ON_ERROR));

        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/NoSilentWiring/Script/without-server.php') . ' ' . escapeshellarg($this->basePath) . ' ' . escapeshellarg(dirname((string) new ReflectionClass(ClassLoader::class)->getFileName(), 2) . '/autoload.php') . ' 2>&1',
            $output,
            $status,
        );

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame('[]', implode("\n", $output));
    }

    private function rebuilt(): PackageManager
    {
        file_put_contents($this->basePath . '/vendor/composer/installed.json', json_encode(['packages' => $this->installed], JSON_THROW_ON_ERROR));

        $manager = new PackageManager($this->basePath);
        $manager->rebuild();

        return $manager;
    }

    private function package(string $name, string $fixture): void
    {
        $root = $this->basePath . '/vendor/' . $name;
        mkdir($root, 0o755, true);
        symlink(__DIR__ . '/NoSilentWiring/' . $fixture, $root . '/Src');

        $this->installed[] = [
            'name' => $name,
            'install-path' => '../' . $name,
            'require-dev' => ['phpdot/container' => '^0.7'],
            'autoload' => ['psr-4' => ['PHPdot\\Package\\Tests\\NoSilentWiring\\' . $fixture . '\\' => 'Src']],
        ];
    }
}
