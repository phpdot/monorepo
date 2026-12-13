<?php

declare(strict_types=1);

/**
 * A listener that names no event.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package\Tests\NoSilentWiring\Deaf;

use PHPdot\Server\Attribute\ServerListener;

#[ServerListener]
final class Deaf
{
    public function __invoke(): void {}
}
