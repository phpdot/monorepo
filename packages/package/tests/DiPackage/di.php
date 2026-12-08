<?php

declare(strict_types=1);

/**
 * The definitions a fixture package ships beside its attributes.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use function PHPdot\Container\singleton;

use PHPdot\Package\Tests\DiPackage\Src\Greeter;

return [
    Greeter::class => singleton(static fn(): Greeter => new Greeter('from di.php')),
    'fixture.name' => singleton(static fn(): ArrayObject => new ArrayObject(['acme/alpha'])),
];
