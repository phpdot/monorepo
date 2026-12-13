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
            Router::class => singleton(static function (ContainerInterface $c) use ($routing): Router {
                $responses = $c->get(ResponseFactoryInterface::class);
                $discovery = $c->get(RouteDiscovery::class);

                if (!$responses instanceof ResponseFactoryInterface || !$discovery instanceof RouteDiscovery) {
                    throw new RoutingException('The container did not yield a response factory and the route discovery for the router.');
                }

                return self::mounted(new Router($c, $responses), $routing, $discovery);
            }),
        ];
    }

    /**
     * Give a router the site's address and its routes: routing-rt's router is mounted the same way.
     *
     * @template T of Router
     *
     * @param T $router
     *
     * @return T
     */
    public static function mounted(Router $router, RoutingConfig $routing, RouteDiscovery $discovery): Router
    {
        if ($routing->url !== '') {
            $router->setBaseUrl($routing->url);
        }

        $router->setBasePath($routing->basePath);
        $discovery->mount($router, $routing->paths);

        return $router;
    }
}
