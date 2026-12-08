<?php

declare(strict_types=1);

/**
 * Scoped Attribute
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Container\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class Scoped
{
    /**
     * @param bool $inherit Whether a child execution unit reads the instance its nearest living ancestor holds.
     */
    public function __construct(
        public readonly bool $inherit = false,
    ) {}
}
