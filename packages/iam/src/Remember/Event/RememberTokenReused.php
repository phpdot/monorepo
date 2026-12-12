<?php

declare(strict_types=1);

/**
 * A remember cookie came back long after it was spent: somebody holds a copy. The device was signed out.
 * A listener may handle it in the background. Its actor is the guest: nobody proved who sent the cookie.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Remember\Event;

use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;

final readonly class RememberTokenReused implements AsyncEventInterface
{
    public function __construct(
        public Envelope $envelope,
        public string $identityId,
        public string $identityType,
        public string $deviceId,
    ) {}
}
