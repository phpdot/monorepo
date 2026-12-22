<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Unit;

use PHPdot\Cdc\CdcDefinitions;
use PHPdot\Cdc\ChangeListenerClasses;
use PHPdot\Cdc\ChangeListeners;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Tests\Support\Listeners\BreaksOnDelete;
use PHPdot\Cdc\Tests\Support\Listeners\BreaksOnLikes;
use PHPdot\Cdc\Tests\Support\Listeners\CountsFolders;
use PHPdot\Cdc\Tests\Support\Listeners\TellsPosts;
use PHPdot\Cdc\Tests\Support\Listeners\TellsRepliesTogether;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CdcDefinitionsTest extends TestCase
{
    private const string LISTENERS = __DIR__ . '/../Support/Listeners';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot_cdc_definitions_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function optimizeKeepsTheClassesAScanReadsListenersFrom(): void
    {
        file_put_contents($this->dir . '/cdc.php', '<?php return ' . var_export(['paths' => [self::LISTENERS]], true) . ';');

        $discovered = new ChangeListenerClasses()->discover(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest());
        $kept = array_values(array_filter($discovered['found'], is_string(...)));
        sort($kept);

        self::assertSame([self::LISTENERS], $discovered['paths']);

        self::assertSame([BreaksOnDelete::class, BreaksOnLikes::class, CountsFolders::class, TellsPosts::class, TellsRepliesTogether::class], $kept);
    }

    #[Test]
    public function keptListenersAreTheOnesAScanFinds(): void
    {
        file_put_contents($this->dir . '/cdc.php', '<?php return ' . var_export(['paths' => [$this->dir . '/no-such-folder']], true) . ';');
        $manager = new PackageManager($this->dir);
        $manager->cache(ChangeListenerClasses::NAME, KeptDiscovery::of([$this->dir . '/no-such-folder'], [BreaksOnDelete::class, BreaksOnLikes::class, CountsFolders::class, TellsPosts::class, TellsRepliesTogether::class]));

        $kept = new ContainerBuilder()
            ->addDefinitions(CdcDefinitions::definitions(new Configuration($this->dir), $manager->loadedManifest()))
            ->build()
            ->get(ChangeListeners::class);

        self::assertInstanceOf(ChangeListeners::class, $kept);
        self::assertEquals(new ChangeListeners(new CdcConfig([self::LISTENERS]))->all(), $kept->all());
    }

    #[Test]
    public function listenersKeptForOtherFoldersAreNeverRead(): void
    {
        file_put_contents($this->dir . '/cdc.php', '<?php return ' . var_export(['paths' => [self::LISTENERS]], true) . ';');
        $manager = new PackageManager($this->dir);
        $manager->cache(ChangeListenerClasses::NAME, KeptDiscovery::of([self::LISTENERS, '/app/Demo'], [TellsPosts::class]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('than config names now (' . self::LISTENERS . ')');

        new ContainerBuilder()
            ->addDefinitions(CdcDefinitions::definitions(new Configuration($this->dir), $manager->loadedManifest()))
            ->build()
            ->get(ChangeListeners::class);
    }
}
