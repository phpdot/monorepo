<?php

declare(strict_types=1);

/**
 * One account at a provider that an owner connected, as it is stored. Its tokens are sealed.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Access;

final readonly class Connection
{
    /**
     * @param string $id
     * @param string $owner Whoever the connection belongs to, as the application names them
     * @param string $provider
     * @param string $accountId The account at the provider; an owner may connect several
     * @param list<string> $scopes
     * @param string $accessToken Sealed
     * @param string|null $refreshToken Sealed
     * @param int|null $expiresAt
     * @param ConnectionStatus $status
     * @param int $leaseUntil Until when a refresher holds it, or leaves it alone after a failure
     * @param string|null $lastError
     * @param int|null $refreshedAt
     */
    public function __construct(
        public string $id,
        public string $owner,
        public string $provider,
        public string $accountId,
        public array $scopes,
        public string $accessToken,
        public string|null $refreshToken,
        public int|null $expiresAt,
        public ConnectionStatus $status = ConnectionStatus::ACTIVE,
        public int $leaseUntil = 0,
        public string|null $lastError = null,
        public int|null $refreshedAt = null,
    ) {}
}
