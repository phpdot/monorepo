<?php

declare(strict_types=1);

/**
 * Finds the route providers in the project's folders, ordered by declared priority then class name. `optimize`
 * keeps the list; the router is mounted from it without scanning.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing;

use PHPdot\Attribute\Registry;
use PHPdot\Attribute\Scanner;
use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\DiscoveryInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Routing\Attribute\Routes;
use PHPdot\Routing\Config\RoutingConfig;
use PHPdot\Routing\Contract\RouteProviderInterface;
use PHPdot\Routing\Exception\RoutingException;

final readonly class RouteProviders implements DiscoveryInterface
{
    public const string NAME = 'routing.providers';

    public function __construct(
        private Scanner $scanner = new Scanner(),
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return array{paths: list<string>, found: array<mixed>}
     */
    public function discover(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $paths = $config->dto('routing', RoutingConfig::class)->paths;

        return KeptDiscovery::of($paths, $this->in($paths));
    }

    /**
     * The providers in the folders. The scan is unfiltered because findImplementing() reads an interface list a
     * filtered scan omits.
     *
     * @param list<string> $directories
     *
     * @throws RoutingException When no directory exists
     *
     * @return list<class-string>
     */
    public function in(array $directories): array
    {
        $paths = array_values(array_filter($directories, is_dir(...)));

        if ($paths === []) {
            throw new RoutingException(
                'No route provider directory exists. Looked in: ' . implode(', ', $directories),
            );
        }

        return $this->order($this->scanner->scan($paths));
    }

    /**
     * Providers by descending priority, then class name, never by scan order.
     *
     * @return list<class-string>
     */
    private function order(Registry $registry): array
    {
        $priorities = [];

        foreach ($registry->findByAttribute(Routes::class) as $result) {
            if ($result->instance instanceof Routes) {
                $priorities[$result->class] = $result->instance->priority;
            }
        }

        $classes = array_values(array_filter(
            $registry->findImplementing(RouteProviderInterface::class),
            static fn(string $class): bool => class_exists($class),
        ));

        usort($classes, static fn(string $a, string $b): int
            => [$priorities[$b] ?? 0, $a] <=> [$priorities[$a] ?? 0, $b]);

        return $classes;
    }
}
