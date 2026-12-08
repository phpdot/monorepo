<?php

declare(strict_types=1);

/**
 * An identity gave its last allowed wrong second-step answer: until the window runs out no
 * answer is read, the right one included. Dispatched once, when the door closes.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep\Event;

final readonly class SecondStepClosed
{
    /**
     * @param string $identityId
     * @param string $identityType
     * @param string $kind The factor the last wrong answer was given with
     * @param bool $confirming Whether a signed-in identity was confirming an action, not signing in
     */
    public function __construct(
        public string $identityId,
        public string $identityType,
        public string $kind,
        public bool $confirming,
    ) {}
}
