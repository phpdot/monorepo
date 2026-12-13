<?php

declare(strict_types=1);

/**
 * Who is acting now, in the platform's actor format (`user:42`), for an event's or a queued mail's envelope.
 *
 * Without a sign-in package nobody is ever signed in, and the actor is `system`.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Security;

interface CurrentActorInterface
{
    /**
     * The actor acting now; `system` when no person or client is.
     *
     * @return string
     */
    public function actor(): string;
}
