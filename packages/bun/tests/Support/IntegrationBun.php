<?php

declare(strict_types=1);

namespace PHPdot\Bun\Tests\Support;

use PHPdot\Bun\Bun;
use PHPdot\Bun\Config\BunConfig;
use PHPdot\Bun\Process\BunProcess;
use PHPdot\Bun\Process\ProcessRunnerInterface;
use PHPdot\Container\ContainerBuilder;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Builds a real Bun service for the integration tests. The #[Singleton] attribute scan autowires the
 * whole dependency graph; the only thing supplied here is the process runner binding the #[Binds]
 * attribute declares (a real app gets it from phpdot/package's generated definitions) plus the
 * test's BunConfig. The HTTP client is bun's own, by #[Inject]. No hand-assembled graph, no service provider.
 */
final class IntegrationBun
{
    public static function create(null|string $resourcesDir = null): Bun
    {
        $resources = $resourcesDir ?? sys_get_temp_dir() . '/phpdot-bun-it-resources';

        $container = (new ContainerBuilder())
            ->scanAttributesIn(dirname(__DIR__, 2) . '/src')
            ->addDefinitions([
                ProcessRunnerInterface::class => static fn(ContainerInterface $c) => $c->get(BunProcess::class),
                BunConfig::class => static fn(): BunConfig => new BunConfig(
                    resourcesDir: $resources,
                    outputDir: $resources . '/public/build',
                ),
            ])
            ->build();

        $bun = $container->get(Bun::class);
        if (! $bun instanceof Bun) {
            throw new RuntimeException('Bun could not be resolved from the container');
        }

        return $bun;
    }
}
