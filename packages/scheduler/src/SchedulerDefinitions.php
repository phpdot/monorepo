<?php

declare(strict_types=1);

/**
 * The scheduler's store, on the database connection config/scheduler.php names.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Scheduler;

use function PHPdot\Container\scoped;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Database\Config\DatabaseConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Scheduler\Config\SchedulerConfig;
use PHPdot\Scheduler\Contract\SchedulerStoreInterface;
use PHPdot\Scheduler\Exception\SchedulerException;
use PHPdot\Scheduler\Store\RelationalStore;
use Psr\Container\ContainerInterface;

#[Definitions]
final class SchedulerDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $scheduler = $config->dto('scheduler', SchedulerConfig::class);
        $id = $config->dto('database', DatabaseConfig::class)->id($scheduler->connection);

        return [
            SchedulerStoreInterface::class => scoped(static function (ContainerInterface $c) use ($id, $scheduler): SchedulerStoreInterface {
                $connection = $c->get($id);
                $tracer = $c->get(TracerInterface::class);

                if (!$connection instanceof DatabaseConnection || !$tracer instanceof TracerInterface) {
                    throw new SchedulerException("The container did not yield the database connection '{$id}' and a tracer for the scheduler's store.");
                }

                return new RelationalStore($connection, $tracer, config: $scheduler);
            }),
        ];
    }
}
