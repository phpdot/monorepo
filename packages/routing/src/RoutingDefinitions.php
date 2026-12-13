<?php

declare(strict_types=1);

/**
 * The router, mounted from the route providers under config/routing.php's paths, and the one RouteDiscovery that
 * mounted it, so routing:list names the provider of each route.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Routing\Config\RoutingConfig;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Verifier\UniqueRouteNames;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;

#[Definitions]
final class RoutingDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $routing = $config->dto('routing', RoutingConfig::class);

        return [
            RouteDiscovery::class => singleton(static fn(ContainerInterface $c): RouteDiscovery => new RouteDiscovery(
                $c,
                verifiers: $routing->uniqueNames ? [new UniqueRouteNames()] : [],
            )),
            Router::class => singleton(static function (ContainerInterface $c) use ($routing, $manifest): Router {
                $responses = $c->get(ResponseFactoryInterface::class);
                $discovery = $c->get(RouteDiscovery::class);

                if (!$responses instanceof ResponseFactoryInterface || !$discovery instanceof RouteDiscovery) {
                    throw new RoutingException('The container did not yield a response factory and the route discovery for the router.');
                }

                return self::mounted(new Router($c, $responses), $routing, $discovery, $manifest);
            }),
        ];
    }

    /**
     * Give a router the site's address and its routes, from what `optimize` kept or else a scan of the configured
     * folders: routing-rt's router is mounted the same way.
     *
     * @template T of Router
     *
     * @param T $router
     *
     * @return T
     */
    public static function mounted(Router $router, RoutingConfig $routing, RouteDiscovery $discovery, ManifestInterface $manifest): Router
    {
        if ($routing->url !== '') {
            $router->setBaseUrl($routing->url);
        }

        $router->setBasePath($routing->basePath);
        $kept = KeptDiscovery::found($manifest, RouteProviders::NAME, $routing->paths);

        if ($kept === null) {
            $discovery->mount($router, $routing->paths);

            return $router;
        }

        $providers = [];

        foreach ($kept as $class) {
            $providers[] = is_string($class) && class_exists($class) ? $class : throw new RoutingException("The routes optimize kept name a class that no longer exists: run optimize again or optimize:clear.");
        }

        $discovery->mountProviders($router, $providers, 'what optimize kept');

        return $router;
    }
}
