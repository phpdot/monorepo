<?php

declare(strict_types=1);

/**
 * An identity connected a provider account: it signs them in from now on.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInLinks\Event;

final readonly class SignInLinkConnected
{
    public function __construct(
        public string $identityId,
        public string $identityType,
        public string $provider,
        public string $subject,
    ) {}
}
