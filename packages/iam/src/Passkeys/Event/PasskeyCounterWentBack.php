<?php

declare(strict_types=1);

/**
 * A passkey answered with a counter that did not go up: its authenticator may have been
 * copied. The answer was refused and nothing was kept from it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys\Event;

final readonly class PasskeyCounterWentBack
{
    public function __construct(
        public string $identityId,
        public string $identityType,
        public string $passkeyId,
    ) {}
}
