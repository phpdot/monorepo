<?php

declare(strict_types=1);

/**
 * The scheduler's stores: the one the worker runs on, and the one the commands
 * that change what runs write on, each on the connection config/scheduler.php
 * names for it.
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
use PHPdot\Scheduler\Contract\SchedulerAdminStoreInterface;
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
        $database = $config->dto('database', DatabaseConfig::class);
        $id = $database->id($scheduler->connection);
        $adminId = $database->id($scheduler->adminConnection ?? $scheduler->connection);

        return [
            SchedulerStoreInterface::class => scoped(static fn(ContainerInterface $c): SchedulerStoreInterface => self::store($c, $id, $scheduler)),
            SchedulerAdminStoreInterface::class => scoped(static fn(ContainerInterface $c): SchedulerAdminStoreInterface => self::store($c, $adminId, $scheduler)),
        ];
    }

    /**
     * @param ContainerInterface $c The container holding the connection and the tracer
     * @param string $id The connection's container id
     * @param SchedulerConfig $scheduler The scheduler's settings
     *
     * @throws SchedulerException When the container does not hold the connection or a tracer.
     *
     * @return RelationalStore The store on that connection.
     */
    private static function store(ContainerInterface $c, string $id, SchedulerConfig $scheduler): RelationalStore
    {
        $connection = $c->get($id);
        $tracer = $c->get(TracerInterface::class);

        if (!$connection instanceof DatabaseConnection || !$tracer instanceof TracerInterface) {
            throw new SchedulerException("The container did not yield the database connection '{$id}' and a tracer for the scheduler's store.");
        }

        return new RelationalStore($connection, $tracer, config: $scheduler);
    }
}
