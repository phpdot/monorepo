<?php

declare(strict_types=1);

/**
 * The tracer the server writes its own lines through, asked from the container at the moment a
 * line is written: the server is assembled in the master before the fork, where no service may
 * be built, so it never holds one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Trace;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Server\Exception\ServerException;
use Psr\Container\ContainerInterface;

final class BoundTracer
{
    /**
     * @throws ServerException When the container binds no tracer.
     */
    public static function of(ContainerInterface $container): TracerInterface
    {
        $tracer = $container->has(TracerInterface::class) ? $container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface
            ? $tracer
            : throw new ServerException('The server writes its lines through a TracerInterface: bind one in the container.');
    }
}
