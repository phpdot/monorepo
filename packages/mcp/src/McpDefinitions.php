<?php

declare(strict_types=1);

/**
 * The MCP endpoint's session store, by the name config/mcp.php gives (file or redis, a store of its own), the tools
 * (from what `optimize` kept, else a scan), and who is acting behind a request: iam's bridge, which the boot stops
 * without.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Mcp;

use PHPdot\Cache\Driver\FileDriver;
use PHPdot\Cache\Driver\RedisDriver;
use PHPdot\Cache\Store;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\KeptDiscovery;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Iam\Authorization\Contract\AuthorizerInterface;
use PHPdot\Mcp\Bridge\IamActorResolver;
use PHPdot\Mcp\Contract\ActorResolverInterface;
use PHPdot\Mcp\Contract\McpSessionStoreInterface;
use PHPdot\Mcp\Exception\ConfigurationException;
use PHPdot\Mcp\Server\McpConfig;
use PHPdot\Mcp\Server\McpSessions;
use PHPdot\Mcp\Tool\ToolClasses;
use PHPdot\Mcp\Tool\ToolRegistry;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Redis\RedisConnection;
use Psr\Container\ContainerInterface;
use Redis;

#[Definitions]
final class McpDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws ConfigurationException When phpdot/iam is missing, or the redis session store without phpdot/redis
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $mcp = $config->dto('mcp', McpConfig::class);

        if (!interface_exists(AuthorizerInterface::class)) {
            throw ConfigurationException::missing('phpdot/iam, whose bridge answers ActorResolverInterface: who is acting behind an MCP request');
        }

        return [
            McpSessionStoreInterface::class => singleton($mcp->sessions === 'redis' ? self::redis($mcp, $config) : static fn(): McpSessionStoreInterface => new McpSessions(new Store(new FileDriver($mcp->sessionPath)))),
            ToolRegistry::class => singleton(static function (ContainerInterface $c) use ($mcp, $manifest): ToolRegistry {
                $kept = KeptDiscovery::found($manifest, ToolClasses::NAME, $mcp->discoveryDirs);
                $classes = null;

                if ($kept !== null) {
                    $classes = [];

                    foreach ($kept as $class) {
                        $classes[] = is_string($class) && class_exists($class) ? $class : throw ConfigurationException::missing('the tool classes optimize kept, one of which no longer exists: run optimize again or optimize:clear');
                    }
                }

                return new ToolRegistry($c, $mcp, classes: $classes);
            }),
            ActorResolverInterface::class => scoped(static function (ContainerInterface $c): ActorResolverInterface {
                $authorizer = $c->get(AuthorizerInterface::class);

                if (!$authorizer instanceof AuthorizerInterface) {
                    throw ConfigurationException::missing('an AuthorizerInterface from the container');
                }

                return new IamActorResolver($authorizer);
            }),
        ];
    }

    /**
     * @throws ConfigurationException
     *
     * @return \Closure(ContainerInterface): McpSessionStoreInterface
     */
    private static function redis(McpConfig $mcp, ConfigurationInterface $config): \Closure
    {
        if (!class_exists(RedisConnection::class)) {
            throw ConfigurationException::missing('phpdot/redis, which the redis session store (mcp.sessions) runs on');
        }

        $id = $config->dto('redis', RedisConnectionsConfig::class)->idOf($mcp->sessionConnection, 'config/mcp.php');
        $prefix = $mcp->sessionPrefix;

        return static fn(ContainerInterface $c): McpSessionStoreInterface => new McpSessions(new Store(new RedisDriver(
            static function () use ($c, $id): Redis {
                $redis = $c->get($id);

                return $redis instanceof RedisConnection
                    ? $redis->getClient()
                    : throw ConfigurationException::missing("a Redis connection under the container entry '{$id}'");
            },
            $prefix,
        )));
    }
}
