<?php

declare(strict_types=1);

/**
 * A fixture for the serializer and worker tests.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Tests\Support;

final readonly class NotAnEvent
{
    public function __construct(public string $user_id) {}
}
