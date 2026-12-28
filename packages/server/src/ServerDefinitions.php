<?php

declare(strict_types=1);

/**
 * `server.handler`, the root handler the start command serves: the project's RequestHandlerInterface, which a package
 * that wraps it (routing-rt's WebSocket adapter) replaces by declaring it. Also stops the boot when the cluster
 * registry is on without phpdot/redis.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server;

use PHPdot\Container\Scope;
use PHPdot\Container\ScopedContainer;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Server\Config\ServerConfig;
use PHPdot\Server\Exception\ServerException;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Definitions]
final class ServerDefinitions implements DefinitionsProviderInterface
{
    /**
     * The id the start command serves.
     */
    public const string HANDLER = 'server.handler';

    /**
     * @throws ServerException When the cluster registry or the numbers are on and phpdot/redis is not installed
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $master = $config->dto('server.master', ServerConfig::class);

        foreach (['cluster' => $master->cluster, 'numbers' => $master->numbers] as $key => $on) {
            if ($on && !class_exists(\PHPdot\Redis\RedisConnection::class)) {
                throw new ServerException("config/server/master.php turns '{$key}' on, which needs phpdot/redis; install it or turn it off.");
            }
        }

        return [
            self::HANDLER => singleton(static fn(ContainerInterface $c): RequestHandlerInterface => self::rootHandler($c)),
        ];
    }

    /**
     * The project's request handler, which the server holds for a worker's life: bound scoped or transient, the
     * first request's pipeline would serve every later one, so the boot stops instead.
     *
     * @throws ServerException When the handler is not one, or is not bound once per worker
     */
    public static function rootHandler(ContainerInterface $c): RequestHandlerInterface
    {
        $container = $c->has(ContainerInterface::class) ? $c->get(ContainerInterface::class) : $c;
        $scope = $container instanceof ScopedContainer ? $container->scope(RequestHandlerInterface::class) : null;

        if ($scope === Scope::SCOPED || $scope === Scope::TRANSIENT) {
            throw new ServerException('Bind ' . RequestHandlerInterface::class . ' with singleton(): the server keeps the project\'s pipeline for a worker\'s life, and a ' . strtolower($scope->name) . ' one would serve the first request\'s to every other.');
        }

        $handler = $c->get(RequestHandlerInterface::class);

        return $handler instanceof RequestHandlerInterface
            ? $handler
            : throw new ServerException('The container entry ' . RequestHandlerInterface::class . ' is not a request handler.');
    }
}
