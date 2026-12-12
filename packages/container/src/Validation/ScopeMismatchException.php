<?php

declare(strict_types=1);

/**
 * Scope Mismatch Exception
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Validation;

use PHPdot\Container\Exception\ContainerException;
use PHPdot\Container\Scope;

final class ScopeMismatchException extends ContainerException
{
    /**
     * Create the exception for a service consuming a shorter-lived dependency.
     *
     * @param string $serviceId
     * @param Scope $serviceScope
     * @param string $dependencyId
     * @param Scope $dependencyScope
     * @param list<string> $through The entries between the two, in order
     */
    public function __construct(
        string $serviceId,
        Scope $serviceScope,
        string $dependencyId,
        Scope $dependencyScope,
        array $through = [],
    ) {
        $message = sprintf(
            "Service \"%s\" is registered as %s but depends on \"%s\" which is %s%s.\n\n"
            . "A %s service cannot depend on a %s service because the %s outlives the scope boundary.\n\n"
            . "Solutions:\n"
            . "  - Change \"%s\" to %s\n"
            . "  - Inject DI\\FactoryInterface instead and resolve at call-time\n",
            $serviceId,
            $serviceScope->value,
            $dependencyId,
            $dependencyScope->value,
            $through === [] ? '' : ', through ' . implode(' -> ', $through),
            $serviceScope->value,
            $dependencyScope->value,
            $serviceScope->value,
            $serviceId,
            $dependencyScope->value,
        );

        parent::__construct($message);
    }

    /**
     * A singleton that would keep the scoped service at the end of a path.
     *
     * @param string $singleton
     * @param non-empty-list<string> $path
     *
     * @return self
     */
    public static function through(string $singleton, array $path): self
    {
        $scoped = array_pop($path);

        return new self($singleton, Scope::SINGLETON, $scoped, Scope::SCOPED, $path);
    }
}
