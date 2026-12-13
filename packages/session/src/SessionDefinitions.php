<?php

declare(strict_types=1);

/**
 * The session contract, bound to the request's session, and the handler config/session.php names: redis (on a named
 * Redis connection, borrowed per request), file (in savePath) or array (one worker's memory, tests only).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session;

use PHPdot\Container\Definition\ScopedDefinition;

use function PHPdot\Container\scoped;
use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Contracts\Session\SessionHandlerInterface;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Redis\Config\RedisConnectionsConfig;
use PHPdot\Redis\RedisConnection;
use PHPdot\Session\Exception\SessionConfigException;
use PHPdot\Session\Exception\SessionException;
use PHPdot\Session\Handler\ArrayHandler;
use PHPdot\Session\Handler\FileHandler;
use PHPdot\Session\Handler\RedisHandler;
use Psr\Container\ContainerInterface;

#[Definitions]
final class SessionDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws SessionConfigException When the redis handler is chosen and phpdot/redis is not installed
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $session = $config->dto('session', SessionConfig::class);

        return [
            SessionInterface::class => scoped(static function (ContainerInterface $c): SessionInterface {
                $scope = $c->get(SessionScope::class);

                return $scope instanceof SessionScope
                    ? $scope->session()
                    : throw new SessionException('The container entry ' . SessionScope::class . ' is not the session scope.');
            }),
            SessionHandlerInterface::class => match ($session->handler) {
                'file' => singleton(static fn(): SessionHandlerInterface => new FileHandler($session->savePath)),
                'array' => singleton(static function (ContainerInterface $c): SessionHandlerInterface {
                    $handler = $c->get(ArrayHandler::class);

                    return $handler instanceof ArrayHandler
                        ? $handler
                        : throw new SessionException('The container entry ' . ArrayHandler::class . ' is not the array handler.');
                }),
                default => self::redis($session, $config),
            },
        ];
    }

    /**
     * The redis handler, on the request's connection of the Redis connection the config names.
     *
     * @throws SessionConfigException When phpdot/redis is not installed
     */
    private static function redis(SessionConfig $session, ConfigurationInterface $config): ScopedDefinition
    {
        if (!class_exists(RedisConnection::class)) {
            throw new SessionConfigException("config/session.php chooses the redis handler, which needs phpdot/redis; install it or choose 'file'.");
        }

        $id = $config->dto('redis', RedisConnectionsConfig::class)->idOf($session->connection, 'config/session.php');
        $prefix = $session->prefix;

        return scoped(static function (ContainerInterface $c) use ($id, $prefix): SessionHandlerInterface {
            $connection = $c->get($id);

            return $connection instanceof RedisConnection
                ? new RedisHandler($connection->getClient(), $prefix)
                : throw new SessionException("The container entry '{$id}' is not a Redis connection.");
        });
    }
}
