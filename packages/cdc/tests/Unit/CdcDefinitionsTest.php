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
use PHPdot\Cdc\Tests\Support\Listeners\CountsFolders;
use PHPdot\Cdc\Tests\Support\Listeners\TellsPosts;
use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Package\PackageManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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

        $kept = new ChangeListenerClasses()->discover(new Configuration($this->dir), new PackageManager($this->dir)->loadedManifest());
        sort($kept);

        self::assertSame([BreaksOnDelete::class, CountsFolders::class, TellsPosts::class], $kept);
    }

    #[Test]
    public function keptListenersAreTheOnesAScanFinds(): void
    {
        file_put_contents($this->dir . '/cdc.php', '<?php return ' . var_export(['paths' => [$this->dir . '/no-such-folder']], true) . ';');
        $manager = new PackageManager($this->dir);
        $manager->cache(ChangeListenerClasses::NAME, [BreaksOnDelete::class, CountsFolders::class, TellsPosts::class]);

        $kept = new ContainerBuilder()
            ->addDefinitions(CdcDefinitions::definitions(new Configuration($this->dir), $manager->loadedManifest()))
            ->build()
            ->get(ChangeListeners::class);

        self::assertInstanceOf(ChangeListeners::class, $kept);
        self::assertEquals(new ChangeListeners(new CdcConfig([self::LISTENERS]))->all(), $kept->all());
    }
}
