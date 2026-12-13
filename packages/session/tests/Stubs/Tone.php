<?php

declare(strict_types=1);

/**
 * How a message reads, kept by its value.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Stubs;

enum Tone: string
{
    case ERROR = 'error';
}
