<?php

declare(strict_types=1);

/**
 * A stub that can be made to hold itself, and leaves one property unset.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Stubs;

final class Holder
{
    public Holder|null $inside = null;

    public string $unset;
}
