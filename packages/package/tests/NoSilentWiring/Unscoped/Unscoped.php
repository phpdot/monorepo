<?php

declare(strict_types=1);

/**
 * Binds an id with no scope attribute.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\NoSilentWiring\Unscoped;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Package\Tests\NoSilentWiring\Contract\SharedInterface;

#[Binds(SharedInterface::class)]
final class Unscoped implements SharedInterface {}
