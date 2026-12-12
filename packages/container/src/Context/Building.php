<?php

declare(strict_types=1);

/**
 * What one context is building now.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Context;

final class Building
{
    /**
     * @var list<string> The scoped and transient entries being built, outermost first
     */
    public array $stack = [];

    /**
     * The singleton that will keep what is being built, or null when nobody does.
     */
    public string|null $owner = null;

    /**
     * Whether make() is building an object the container does not keep.
     */
    public bool $made = false;
}
