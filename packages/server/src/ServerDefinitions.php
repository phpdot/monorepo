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
     * @throws ServerException When the cluster registry is on and phpdot/redis is not installed
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        if ($config->dto('server.master', ServerConfig::class)->cluster && !class_exists(\PHPdot\Redis\RedisConnection::class)) {
            throw new ServerException("config/server/master.php turns the cluster registry on ('cluster' => true), which needs phpdot/redis; install it or turn it off.");
        }

        return [
            self::HANDLER => singleton(static function (ContainerInterface $c): RequestHandlerInterface {
                $handler = $c->get(RequestHandlerInterface::class);

                return $handler instanceof RequestHandlerInterface
                    ? $handler
                    : throw new ServerException('The container entry ' . RequestHandlerInterface::class . ' is not a request handler.');
            }),
        ];
    }
}
