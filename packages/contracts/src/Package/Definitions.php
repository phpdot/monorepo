<?php

declare(strict_types=1);

/**
 * Marks a package's one definitions provider (a DefinitionsProviderInterface).
 *
 * A provider never defines an id another package defines, unless it names it here; it may name only ids of a
 * package it requires, whose provider then runs before it. Any other id defined twice stops the build.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Package;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Definitions
{
    /**
     * @param list<string> $replaces Ids a required package defines that this provider replaces
     */
    public function __construct(
        public array $replaces = [],
    ) {}
}
