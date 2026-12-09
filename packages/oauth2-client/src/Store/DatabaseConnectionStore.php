<?php

declare(strict_types=1);

/**
 * Connections in a database table. A connection is claimed with a plain update that only one caller can win, so it works the same on every driver.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Store;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\OAuth2\Client\Access\Connection;
use PHPdot\OAuth2\Client\Access\ConnectionStatus;
use PHPdot\OAuth2\Client\Config\OAuth2ClientConfig;
use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;
use Throwable;

#[Scoped]
#[Binds(ConnectionStoreInterface::class)]
final readonly class DatabaseConnectionStore implements ConnectionStoreInterface
{
    private const int ERROR_LENGTH = 500;

    private const int CANDIDATES = 10;

    public function __construct(
        private DatabaseConnection $connection,
        private OAuth2ClientConfig $config,
    ) {}

    public function identify(string $owner, string $provider, string $accountId): string|null
    {
        $row = $this->connection->selectOne("SELECT id FROM {$this->config->table} WHERE owner = ? AND provider = ? AND account_id = ?", [$owner, $provider, $accountId]);
        $id = $row['id'] ?? null;

        return is_string($id) ? $id : null;
    }

    public function save(Connection $connection, int $now): bool
    {
        $holder = $this->identify($connection->owner, $connection->provider, $connection->accountId);

        if ($holder !== null && $holder !== $connection->id) {
            return false;
        }

        $values = [implode(' ', $connection->scopes), $connection->accessToken, $connection->refreshToken, $connection->expiresAt, $now];

        if ($holder !== null) {
            $this->connection->affectingStatement(
                "UPDATE {$this->config->table} SET scopes = ?, access_token = ?, refresh_token = ?, expires_at = ?, status = 'active', lease_until = 0, last_error = NULL, refreshed_at = ? WHERE id = ?",
                [...$values, $connection->id],
            );

            return true;
        }

        try {
            $this->connection->affectingStatement(
                "INSERT INTO {$this->config->table} (id, owner, provider, account_id, scopes, access_token, refresh_token, expires_at, status, lease_until, refreshed_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', 0, ?, ?)",
                [$connection->id, $connection->owner, $connection->provider, $connection->accountId, ...$values, $now],
            );
        } catch (Throwable $failure) {
            if ($this->identify($connection->owner, $connection->provider, $connection->accountId) === null) {
                throw $failure;
            }

            return false;
        }

        return true;
    }

    public function find(string $id): Connection|null
    {
        $row = $this->connection->selectOne("SELECT * FROM {$this->config->table} WHERE id = ?", [$id]);

        return $row === null ? null : self::read($row);
    }

    public function ownedBy(string $owner, string|null $provider = null): array
    {
        $rows = $provider === null
            ? $this->connection->select("SELECT * FROM {$this->config->table} WHERE owner = ? ORDER BY created_at, id", [$owner])
            : $this->connection->select("SELECT * FROM {$this->config->table} WHERE owner = ? AND provider = ? ORDER BY created_at, id", [$owner, $provider]);

        $connections = [];

        foreach ($rows->all() as $row) {
            $connections[] = self::read($row);
        }

        return $connections;
    }

    public function claim(int $expiringBefore, int $leaseUntil, int $now): Connection|null
    {
        $candidates = $this->connection->select(
            sprintf("SELECT id, lease_until FROM {$this->config->table} WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at < ? AND lease_until < ? ORDER BY expires_at ASC LIMIT %d", self::CANDIDATES),
            [$expiringBefore, $now],
        )->all();

        foreach ($candidates as $row) {
            $id = $row['id'] ?? null;
            $seen = $row['lease_until'] ?? null;

            if (!is_string($id) || !is_numeric($seen) || (int) $seen === $leaseUntil) {
                continue;
            }

            $taken = $this->connection->affectingStatement(
                "UPDATE {$this->config->table} SET lease_until = ? WHERE id = ? AND lease_until = ? AND status = 'active'",
                [$leaseUntil, $id, (int) $seen],
            );

            if ($taken === 1) {
                return $this->find($id);
            }
        }

        return null;
    }

    public function refreshed(string $id, int $leaseUntil, string $accessToken, string|null $refreshToken, int|null $expiresAt, int $now, int $aloneUntil = 0): bool
    {
        return $this->connection->affectingStatement(
            "UPDATE {$this->config->table} SET access_token = ?, refresh_token = COALESCE(?, refresh_token), expires_at = ?, lease_until = ?, last_error = NULL, refreshed_at = ? WHERE id = ? AND lease_until = ? AND status = 'active'",
            [$accessToken, $refreshToken, $expiresAt, $aloneUntil, $now, $id, $leaseUntil],
        ) === 1;
    }

    public function failed(string $id, int $leaseUntil, string $error, bool $broken, int $aloneUntil): bool
    {
        return $this->connection->affectingStatement(
            "UPDATE {$this->config->table} SET status = ?, lease_until = ?, last_error = ? WHERE id = ? AND lease_until = ? AND status = 'active'",
            [$broken ? 'broken' : 'active', $broken ? 0 : $aloneUntil, mb_strcut(mb_scrub($error), 0, self::ERROR_LENGTH), $id, $leaseUntil],
        ) === 1;
    }

    public function revoke(string $id): bool
    {
        return $this->connection->affectingStatement(
            "UPDATE {$this->config->table} SET status = 'revoked', access_token = '', refresh_token = NULL, expires_at = NULL, lease_until = 0, last_error = NULL WHERE id = ? AND status <> 'revoked'",
            [$id],
        ) === 1;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function read(array $row): Connection
    {
        $text = static fn(string $name): string|null => is_scalar($row[$name] ?? null) ? (string) $row[$name] : null;
        $number = static fn(string $name): int|null => is_numeric($row[$name] ?? null) ? (int) $row[$name] : null;

        $scopes = preg_split('/\s+/', (string) $text('scopes'), -1, PREG_SPLIT_NO_EMPTY);

        return new Connection(
            id: (string) $text('id'),
            owner: (string) $text('owner'),
            provider: (string) $text('provider'),
            accountId: (string) $text('account_id'),
            scopes: $scopes === false ? [] : $scopes,
            accessToken: (string) $text('access_token'),
            refreshToken: $text('refresh_token'),
            expiresAt: $number('expires_at'),
            status: ConnectionStatus::tryFrom((string) $text('status')) ?? ConnectionStatus::BROKEN,
            leaseUntil: $number('lease_until') ?? 0,
            lastError: $text('last_error'),
            refreshedAt: $number('refreshed_at'),
        );
    }
}
