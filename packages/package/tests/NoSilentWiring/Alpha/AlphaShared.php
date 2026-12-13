<?php

declare(strict_types=1);

/**
 * One of two packages binding the same id.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\NoSilentWiring\Alpha;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Package\Tests\NoSilentWiring\Contract\SharedInterface;

#[Singleton]
#[Binds(SharedInterface::class)]
final class AlphaShared implements SharedInterface {}
