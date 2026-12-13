<?php

declare(strict_types=1);

/**
 * Who is acting when no package answers for a person: the system itself. iam binds CurrentActorInterface to the
 * identity of the request, the console or the worker when it is installed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Envelope;

use PHPdot\Contracts\Security\CurrentActorInterface;

final readonly class SystemActor implements CurrentActorInterface
{
    public function actor(): string
    {
        return 'system';
    }
}
