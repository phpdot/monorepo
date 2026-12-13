<?php

declare(strict_types=1);

/**
 * Who is acting now, in the platform's actor format (`user:42`), for an event's or a queued mail's envelope.
 *
 * Without a sign-in package the actor is always `system`. With one, every entry point has an identity (a person, a
 * client, the console's), so the sign-in package's answer may throw where nothing gave one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Security;

interface CurrentActorInterface
{
    /**
     * The actor acting now; `system` when no sign-in package answers.
     *
     * @return string
     */
    public function actor(): string;
}
