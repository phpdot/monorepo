<?php

declare(strict_types=1);

/**
 * Sessions are being registered, but nothing checks on a request that a session still stands:
 * the revalidator bound is the trusting one. An ended session would keep working, silently.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Exception;

use PHPdot\Iam\Authentication\Contract\IdentityRevalidatorInterface;
use PHPdot\Iam\Sessions\StandingRevalidator;

final class SessionsNotChecked extends IamException
{
    public function __construct()
    {
        parent::__construct(sprintf(
            'A sign-in cannot be registered while %s is bound to the trusting revalidator: a session that was ended would keep working. Bind it to %s (which may wrap your own).',
            IdentityRevalidatorInterface::class,
            StandingRevalidator::class,
        ));
    }
}
