<?php

declare(strict_types=1);

/**
 * Scoped Definition
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Definition;

use Closure;
use PHPdot\Container\Exception\ContainerException;
use PHPdot\Container\Scope;
use Psr\Container\ContainerInterface;

final class ScopedDefinition
{
    /**
     * Create a definition carrying its scope and construction strategy.
     *
     * The onDestroy callback fires at coroutine end in Swoole or reset() in
     * FPM/CLI, when the active context implements ContextDestroyInterface.
     *
     * @param class-string|null $implementation
     * @param Closure|null $factory
     * @param Closure(object, ContainerInterface): void|null $onDestroy Fires when the context ends.
     * @param Scope $scope
     * @param bool $inherit Whether a child execution unit reads the instance its nearest living ancestor holds.
     * @param bool $constructs Whether the factory calls the entry's own constructor with what the container provides, so its parameters tell what it receives.
     *
     * @throws ContainerException When inherit is set on an entry that is not scoped, or that has a destroy callback.
     */
    public function __construct(
        public readonly Scope $scope,
        public readonly string|null $implementation = null,
        public readonly Closure|null $factory = null,
        public readonly Closure|null $onDestroy = null,
        public readonly bool $inherit = false,
        public readonly bool $constructs = false,
    ) {
        if ($inherit && $scope !== Scope::SCOPED) {
            throw new ContainerException('Only a scoped entry can be inherited by child execution units.');
        }

        if ($inherit && $onDestroy !== null) {
            throw new ContainerException(
                'An inherited entry cannot have a destroy callback: a child may still hold it after its owner ends.',
            );
        }
    }

    /**
     * A copy of this definition with the destroy callback attached.
     *
     * @param Closure(object, ContainerInterface): void $callback
     *
     * @return self
     */
    public function withOnDestroy(Closure $callback): self
    {
        return new self($this->scope, $this->implementation, $this->factory, $callback, $this->inherit, $this->constructs);
    }
}
