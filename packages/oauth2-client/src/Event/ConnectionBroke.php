<?php

declare(strict_types=1);

/**
 * A provider no longer honours a connection — the person took the access away, or the refresh token is gone. The owner has to connect again.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Event;

final readonly class ConnectionBroke
{
    public function __construct(
        public string $connection,
        public string $owner,
        public string $provider,
        public string $accountId,
        public string $reason,
    ) {}
}
