<?php

declare(strict_types=1);

/**
 * Lazy objects that remember who keeps them: one is filled long after it was asked for, inside whatever runs then.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Definition;

use Closure;
use DI\Proxy\ProxyFactoryInterface;
use PHPdot\Container\ScopedContainer;

final readonly class OwnedProxyFactory implements ProxyFactoryInterface
{
    /**
     * @param ProxyFactoryInterface $inner
     * @param ScopedContainer $container
     */
    public function __construct(
        private ProxyFactoryInterface $inner,
        private ScopedContainer $container,
    ) {}

    /**
     * @param class-string $className
     * @param Closure $createFunction
     *
     * @return object
     */
    public function createProxy(string $className, Closure $createFunction): object
    {
        return $this->inner->createProxy($className, $this->container->later($createFunction));
    }

    /**
     * @param class-string $className
     *
     * @return void
     */
    public function generateProxyClass(string $className): void
    {
        $this->inner->generateProxyClass($className);
    }
}
