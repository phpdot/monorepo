<?php

declare(strict_types=1);

/**
 * Where an identity's second step stands: whether an authenticator app is on, since when,
 * whether it has answered a sign-in yet, and how many backup codes are left.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep;

final readonly class SecondStepState
{
    /**
     * @param int|null $appSince When the app was confirmed, in epoch seconds; null when no app is on
     * @param bool $appUsed Whether the app has answered since it was confirmed
     * @param int $codes The backup codes that can still be used
     * @param int $passkeys The passkeys the identity holds
     */
    public function __construct(
        public int|null $appSince,
        public bool $appUsed,
        public int $codes,
        public int $passkeys = 0,
    ) {}

    /**
     * The same state, for an identity that holds this many passkeys.
     */
    public function holding(int $passkeys): self
    {
        return new self($this->appSince, $this->appUsed, $this->codes, $passkeys);
    }

    public function app(): bool
    {
        return $this->appSince !== null;
    }

    /**
     * Whether a sign-in must be followed by a second step.
     */
    public function on(): bool
    {
        return $this->app() || $this->passkeys > 0;
    }
}
