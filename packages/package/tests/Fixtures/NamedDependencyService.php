<?php

declare(strict_types=1);

/**
 * A service whose required dependency is one of several entries of a type.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\Fixtures;

use PHPdot\Container\Attribute\Inject;
use PHPdot\Container\Attribute\Singleton;

#[Singleton]
final class NamedDependencyService
{
    public function __construct(
        public readonly SimpleService $default,
        #[Inject('sample.reports')]
        public readonly SimpleService $reports,
    ) {}
}
