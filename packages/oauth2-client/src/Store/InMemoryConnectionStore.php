<?php

declare(strict_types=1);

/**
 * Connections in memory, for tests and single-process use.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Store;

use PHPdot\OAuth2\Client\Access\Connection;
use PHPdot\OAuth2\Client\Access\ConnectionStatus;
use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;

final class InMemoryConnectionStore implements ConnectionStoreInterface
{
    /**
     * @var array<string, Connection>
     */
    private array $connections = [];

    public function identify(string $owner, string $provider, string $accountId): string|null
    {
        foreach ($this->connections as $connection) {
            if ([$connection->owner, $connection->provider, $connection->accountId] === [$owner, $provider, $accountId]) {
                return $connection->id;
            }
        }

        return null;
    }

    public function save(Connection $connection, int $now): bool
    {
        $holder = $this->identify($connection->owner, $connection->provider, $connection->accountId);

        if ($holder !== null && $holder !== $connection->id) {
            return false;
        }

        $this->connections[$connection->id] = new Connection($connection->id, $connection->owner, $connection->provider, $connection->accountId, $connection->scopes, $connection->accessToken, $connection->refreshToken, $connection->expiresAt, refreshedAt: $now);

        return true;
    }

    public function find(string $id): Connection|null
    {
        return $this->connections[$id] ?? null;
    }

    public function ownedBy(string $owner, string|null $provider = null): array
    {
        return array_values(array_filter($this->connections, static fn(Connection $one): bool => $one->owner === $owner && ($provider === null || $one->provider === $provider)));
    }

    public function claim(int $expiringBefore, int $leaseUntil, int $now): Connection|null
    {
        $due = array_filter($this->connections, static fn(Connection $one): bool => $one->status === ConnectionStatus::Active && $one->expiresAt !== null && $one->expiresAt < $expiringBefore && $one->leaseUntil < $now);
        usort($due, static fn(Connection $a, Connection $b): int => $a->expiresAt <=> $b->expiresAt);
        $first = $due[0] ?? null;

        return $first === null ? null : $this->connections[$first->id] = self::with($first, leaseUntil: $leaseUntil);
    }

    public function refreshed(string $id, int $leaseUntil, string $accessToken, string|null $refreshToken, int|null $expiresAt, int $now, int $aloneUntil = 0): bool
    {
        $held = $this->held($id, $leaseUntil);

        if ($held === null) {
            return false;
        }

        $this->connections[$id] = new Connection($held->id, $held->owner, $held->provider, $held->accountId, $held->scopes, $accessToken, $refreshToken ?? $held->refreshToken, $expiresAt, leaseUntil: $aloneUntil, refreshedAt: $now);

        return true;
    }

    public function failed(string $id, int $leaseUntil, string $error, bool $broken, int $aloneUntil): bool
    {
        $held = $this->held($id, $leaseUntil);

        if ($held === null) {
            return false;
        }

        $this->connections[$id] = self::with($held, status: $broken ? ConnectionStatus::Broken : ConnectionStatus::Active, leaseUntil: $broken ? 0 : $aloneUntil, lastError: $error);

        return true;
    }

    public function revoke(string $id): bool
    {
        $known = $this->connections[$id] ?? null;

        if ($known === null || $known->status === ConnectionStatus::Revoked) {
            return false;
        }

        $this->connections[$id] = new Connection($known->id, $known->owner, $known->provider, $known->accountId, $known->scopes, '', null, null, ConnectionStatus::Revoked, 0, null, $known->refreshedAt);

        return true;
    }

    private function held(string $id, int $leaseUntil): Connection|null
    {
        $known = $this->connections[$id] ?? null;

        return $known !== null && $known->status === ConnectionStatus::Active && $known->leaseUntil === $leaseUntil ? $known : null;
    }

    private static function with(Connection $one, ConnectionStatus|null $status = null, int|null $leaseUntil = null, string|null $lastError = null): Connection
    {
        return new Connection($one->id, $one->owner, $one->provider, $one->accountId, $one->scopes, $one->accessToken, $one->refreshToken, $one->expiresAt, $status ?? $one->status, $leaseUntil ?? $one->leaseUntil, $lastError ?? $one->lastError, $one->refreshedAt);
    }
}
