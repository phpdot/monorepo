<?php

declare(strict_types=1);

/**
 * A context provider whose execution units have parents, and can read what an ancestor's context holds.
 *
 * Optional capability beside `ContextProviderInterface`: the DI container feature-detects it with `instanceof`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Container;

interface ContextAncestryInterface
{
    /**
     * Returns the entry held by the nearest living ancestor of the current execution unit, or null when none holds it.
     */
    public function inherited(string $id): object|null;
}
