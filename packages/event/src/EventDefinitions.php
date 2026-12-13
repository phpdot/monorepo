<?php

declare(strict_types=1);

/**
 * The listeners under config/event.php's paths and those the installed packages mark (mail's queued mail), found and
 * loaded: the provider a container builds already holds them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Event\Attribute\Listener;
use PHPdot\Event\Config\EventConfig;
use PHPdot\Event\Contract\ListenerDiscoveryInterface;
use PHPdot\Event\Discovery\AttributeListenerDiscovery;
use PHPdot\Event\Exception\EventException;
use Psr\Container\ContainerInterface;

#[Definitions]
final class EventDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $paths = $config->dto('event', EventConfig::class)->paths;
        $packages = $manifest->attributed(Listener::class);

        return [
            ListenerDiscoveryInterface::class => singleton(static fn(): ListenerDiscoveryInterface => new AttributeListenerDiscovery($paths, $packages)),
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
    }
}
