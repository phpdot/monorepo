<?php

declare(strict_types=1);

/**
 * Keeps connections. Tokens pass through sealed; the store never sees one in the clear.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Contract;

use PHPdot\OAuth2\Client\Access\Connection;

interface ConnectionStoreInterface
{
    /**
     * The id of the connection this owner has to this account at this provider, if any.
     */
    public function identify(string $owner, string $provider, string $accountId): string|null;

    /**
     * Writes a connection under its id, new or again: active, free of any lease and error.
     *
     * @return bool False when another connection already holds the same owner, provider and account, and nothing was written
     */
    public function save(Connection $connection, int $now): bool;

    public function find(string $id): Connection|null;

    /**
     * @return list<Connection>
     */
    public function ownedBy(string $owner, string|null $provider = null): array;

    /**
     * Takes one active connection whose token runs out before the given time and that nobody
     * holds, and holds it until the lease ends. Two callers never get the same one.
     */
    public function claim(int $expiringBefore, int $leaseUntil, int $now): Connection|null;

    /**
     * Writes the renewed tokens and lets go of the connection, in one write. The connection
     * is then left alone until the given time, so a token that lives less than the refresh
     * window is not renewed again at once.
     *
     * @param string $id
     * @param int $leaseUntil The lease the caller holds; nothing is written when it is no longer the one on the connection
     * @param string $accessToken Sealed
     * @param string|null $refreshToken Sealed; the one already kept stays when null
     * @param int|null $expiresAt
     * @param int $now
     * @param int $aloneUntil
     */
    public function refreshed(string $id, int $leaseUntil, string $accessToken, string|null $refreshToken, int|null $expiresAt, int $now, int $aloneUntil = 0): bool;

    /**
     * Records a refresh that failed. A broken connection is never claimed again; another is
     * left alone until the given time.
     *
     * @param string $id
     * @param int $leaseUntil The lease the caller holds
     * @param string $error
     * @param bool $broken
     * @param int $aloneUntil
     */
    public function failed(string $id, int $leaseUntil, string $error, bool $broken, int $aloneUntil): bool;

    /**
     * Marks a connection revoked and forgets its tokens.
     */
    public function revoke(string $id): bool;
}
