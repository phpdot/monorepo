<?php

declare(strict_types=1);

/**
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Package\PackageManager;
use PHPdot\Scheduler\Contract\SchedulerStoreInterface;
use PHPdot\Scheduler\Contract\TaskRunnerInterface;
use PHPdot\Scheduler\Runner\ProcessRunner;
use PHPdot\Scheduler\SchedulerDefinitions;
use PHPdot\Scheduler\Store\RelationalStore;
use PHPdot\Scheduler\Tests\Support\RecordingTracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class SchedulerDefinitionsTest extends TestCase
{
    #[Test]
    public function theStoreRunsOnTheConnectionTheConfigNames(): void
    {
        $dir = sys_get_temp_dir() . '/phpdot_scheduler_definitions_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/scheduler.php', '<?php return ' . var_export(['connection' => 'owner'], true) . ';');
        file_put_contents($dir . '/database.php', '<?php return ' . var_export(['default' => 'main', 'connections' => ['main' => ['driver' => 'sqlite', 'database' => ':memory:'], 'owner' => ['driver' => 'sqlite', 'database' => ':memory:']]], true) . ';');

        try {
            $definitions = SchedulerDefinitions::definitions(new Configuration($dir), new PackageManager($dir)->loadedManifest());
        } finally {
            unlink($dir . '/scheduler.php');
            unlink($dir . '/database.php');
            rmdir($dir);
        }

        $store = new ContainerBuilder()
            ->addDefinitions([
                ...$definitions,
                'db.owner' => new DatabaseConnection(new SqliteConfig(database: ':memory:')),
                TracerInterface::class => new RecordingTracer(),
            ])
            ->build()
            ->get(SchedulerStoreInterface::class);

        self::assertInstanceOf(RelationalStore::class, $store);
    }

    #[Test]
    public function tasksRunAsProcesses(): void
    {
        self::assertSame(TaskRunnerInterface::class, new ReflectionClass(ProcessRunner::class)->getAttributes(Binds::class)[0]->newInstance()->interface);
    }
}
