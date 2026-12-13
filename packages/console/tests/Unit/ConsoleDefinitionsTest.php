<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Console\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Console\Application;
use PHPdot\Console\ConsoleDefinitions;
use PHPdot\Console\Discovery\CommandDiscovery;
use PHPdot\Console\Discovery\ProjectCommands;
use PHPdot\Console\Exception\ConsoleException;
use PHPdot\Console\Tests\Fixtures\GreetCommand;
use PHPdot\Console\Tests\Fixtures\MathAddCommand;
use PHPdot\Console\Tests\Fixtures\PlainClass;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConsoleDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_console_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function thePackagesCommandsComeFromTheManifest(): void
    {
        $symfony = $this->console([])->getSymfonyApplication();

        self::assertTrue($symfony->has('greet'));
        self::assertFalse($symfony->has('math:add'), 'a command the manifest does not name and no folder holds');
    }

    #[Test]
    public function theProjectsCommandsComeFromTheFoldersItNames(): void
    {
        $symfony = $this->console(['paths' => [dirname(__DIR__) . '/Fixtures']])->getSymfonyApplication();

        self::assertTrue($symfony->has('math:add'));
    }

    #[Test]
    public function optimizeKeepsWhatAScanFinds(): void
    {
        file_put_contents($this->dir . '/console.php', '<?php return ' . var_export(['paths' => [dirname(__DIR__) . '/Fixtures']], true) . ';');

        $kept = new ProjectCommands()->discover(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest());

        self::assertSame(KeptDiscovery::of([dirname(__DIR__) . '/Fixtures'], new CommandDiscovery()->discover([dirname(__DIR__) . '/Fixtures'])), $kept);
        self::assertSame(MathAddCommand::class, $kept['found']['math:add'] ?? null);
    }

    #[Test]
    public function keptCommandsAreRegisteredWithoutScanning(): void
    {
        $manager = new PackageManager($this->dir);
        $manager->cache(ProjectCommands::NAME, KeptDiscovery::of([$this->dir . '/no-such-folder'], ['math:add' => MathAddCommand::class]));

        $symfony = $this->console(['paths' => [$this->dir . '/no-such-folder']], $manager)->getSymfonyApplication();

        self::assertTrue($symfony->has('math:add'));
    }

    #[Test]
    public function aStaleKeptCommandNamesTheWayOutThatNeedsNoConsole(): void
    {
        $manager = new PackageManager($this->dir);
        $manager->cache(ProjectCommands::NAME, KeptDiscovery::of([], ['gone' => 'Acme\\Gone']));

        $this->expectException(ConsoleException::class);
        $this->expectExceptionMessage('vendor/bin/package optimize:clear');

        $this->console([], $manager);
    }

    #[Test]
    public function commandsKeptForOtherFoldersStopTheConsoleNamingTheWayOut(): void
    {
        $manager = new PackageManager($this->dir);
        $manager->cache(ProjectCommands::NAME, KeptDiscovery::of(['/app/Site', '/app/Demo'], ['math:add' => MathAddCommand::class]));

        $this->expectException(ConsoleException::class);
        $this->expectExceptionMessage('use vendor/bin/package optimize:clear');

        $this->console(['paths' => ['/app/Site']], $manager);
    }

    /**
     * @param array<string, mixed> $console
     */
    private function console(array $console, null|PackageManager $kept = null): Application
    {
        file_put_contents($this->dir . '/console.php', '<?php return ' . var_export($console, true) . ';');

        $manifest = new class implements ManifestInterface {
            public function translationPaths(): array
            {
                return [];
            }

            public function implementing(string $type): array
            {
                return [];
            }

            public function attributed(string $attribute): array
            {
                return [GreetCommand::class, PlainClass::class];
            }

            public function cached(string $name): array|null
            {
                return null;
            }
        };

        $application = new ContainerBuilder()
            ->addDefinitions(ConsoleDefinitions::definitions(new Configuration($this->dir), $kept?->loadedManifest() ?? $manifest))
            ->build()
            ->get(Application::class);

        self::assertInstanceOf(Application::class, $application);

        return $application;
    }
}
