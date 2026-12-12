<?php

declare(strict_types=1);

/**
 * The listeners of config/event.php, found and loaded: the provider a container builds already
 * holds them. The application overrides either by binding the same id.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use function PHPdot\Container\singleton;

use PHPdot\Event\Config\EventConfig;
use PHPdot\Event\Contract\ListenerDiscoveryInterface;
use PHPdot\Event\Discovery\AttributeListenerDiscovery;
use PHPdot\Event\Exception\EventException;
use PHPdot\Event\ListenerProvider;
use Psr\Container\ContainerInterface;

return [
    ListenerDiscoveryInterface::class => singleton(static function (ContainerInterface $c): ListenerDiscoveryInterface {
        $config = $c->get(EventConfig::class);

        return $config instanceof EventConfig
            ? new AttributeListenerDiscovery($config->paths)
            : throw new EventException('The container entry ' . EventConfig::class . ' is not the event configuration.');
    }),

    ListenerProvider::class => singleton(static function (ContainerInterface $c): ListenerProvider {
        $discovery = $c->get(ListenerDiscoveryInterface::class);
        $container = $c->get(ContainerInterface::class);

        if (!$discovery instanceof ListenerDiscoveryInterface || !$container instanceof ContainerInterface) {
            throw new EventException('The container did not yield the listener discovery and itself.');
        }

        $provider = new ListenerProvider($container);
        $provider->load($discovery->discover());

        return $provider;
    }),
];
