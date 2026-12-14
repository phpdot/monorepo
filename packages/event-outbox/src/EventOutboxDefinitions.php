<?php

declare(strict_types=1);

/**
 * The publication store config/event-outbox.php names (database, on a named connection, or memory) and the relay
 * over the transport another package gives (phpdot/rabbitmq's).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox;

use PHPdot\Container\Definition\ScopedDefinition;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Event\PublicationRecorderInterface;
use PHPdot\Contracts\Event\PublicationStoreInterface;
use PHPdot\Contracts\Event\PublicationTransportInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Database\Config\DatabaseConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\EventOutbox\Config\EventOutboxConfig;
use PHPdot\EventOutbox\Contract\RelayInterface;
use PHPdot\EventOutbox\Exception\EventOutboxException;
use PHPdot\EventOutbox\Store\DatabasePublicationStore;
use PHPdot\EventOutbox\Store\InMemoryPublicationStore;
use Psr\Container\ContainerInterface;

#[Definitions]
final class EventOutboxDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $outbox = $config->dto('event-outbox', EventOutboxConfig::class);

        return [
            PublicationStoreInterface::class => $outbox->store === 'memory'
                ? singleton(static fn(): PublicationStoreInterface => new InMemoryPublicationStore($outbox))
                : self::database($config, $outbox),
            PublicationRecorderInterface::class => scoped(static function (ContainerInterface $c): PublicationRecorderInterface {
                $store = $c->get(PublicationStoreInterface::class);

                return $store instanceof PublicationStoreInterface ? $store : throw new EventOutboxException('The container did not yield the publication store.');
            }),
            RelayInterface::class => scoped(static function (ContainerInterface $c) use ($outbox): RelayInterface {
                if (!$c->has(PublicationTransportInterface::class)) {
                    throw new EventOutboxException('The relay needs a PublicationTransportInterface: install phpdot/rabbitmq, whose provider binds one.');
                }

                $store = $c->get(PublicationStoreInterface::class);
                $transport = $c->get(PublicationTransportInterface::class);

                if (!$store instanceof PublicationStoreInterface || !$transport instanceof PublicationTransportInterface) {
                    throw new EventOutboxException('The container did not yield the publication store and transport.');
                }

                return new Relay($store, $transport, $outbox);
            }),
        ];
    }

    /**
     * The database store, on the connection the config names, in the request's unit of work.
     */
    private static function database(ConfigurationInterface $config, EventOutboxConfig $outbox): ScopedDefinition
    {
        $id = $config->dto('database', DatabaseConfig::class)->id($outbox->connection);

        return scoped(static function (ContainerInterface $c) use ($id, $outbox): PublicationStoreInterface {
            $connection = $c->get($id);

            return $connection instanceof DatabaseConnection
                ? new DatabasePublicationStore($connection, $outbox)
                : throw new EventOutboxException("The container entry '{$id}' is not a database connection.");
        });
    }
}
