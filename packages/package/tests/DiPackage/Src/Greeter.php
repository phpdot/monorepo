<?php

declare(strict_types=1);

/**
 * A service a fixture package declares by attribute and then rebinds in its di.php.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\DiPackage\Src;

use PHPdot\Container\Attribute\Singleton;

#[Singleton]
final class Greeter
{
    public function __construct(public readonly string $greeting = 'from the attribute') {}
}
