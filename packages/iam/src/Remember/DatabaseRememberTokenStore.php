<?php

declare(strict_types=1);

/**
 * Remember tokens in a database table, in plain SQL with the time passed in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Remember;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Remember\Contract\RememberTokenStoreInterface;
use SensitiveParameter;

#[Scoped]
#[Binds(RememberTokenStoreInterface::class)]
final readonly class DatabaseRememberTokenStore implements RememberTokenStoreInterface
{
    private string $table;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $this->table = $config->tablePrefix . 'remember_tokens';
    }

    public function add(string $identityId, string $identityType, string $deviceId, #[SensitiveParameter] string $secretHash, int $expiresAt, int $now): string
    {
        $id = bin2hex(random_bytes(16));

        $this->connection->affectingStatement(
            "INSERT INTO {$this->table} (id, identity_id, identity_type, device_id, secret_hash, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$id, $identityId, $identityType, $deviceId, $secretHash, $now, $expiresAt],
        );

        return $id;
    }

    public function redeem(string $tokenId, #[SensitiveParameter] string $secretHash, int $now, int $grace): Redemption|null
    {
        $row = $this->row($tokenId, $secretHash, $now);

        if ($row === null || ($row['revoked_at'] !== null && $row['consumed_at'] === null)) {
            return null;
        }

        $won = $row['consumed_at'] === null && $this->connection->affectingStatement(
            "UPDATE {$this->table} SET consumed_at = ? WHERE id = ? AND consumed_at IS NULL",
            [$now, $tokenId],
        ) === 1;

        if (!$won && $row['consumed_at'] === null) {
            $row = $this->row($tokenId, $secretHash, $now) ?? $row;
        }

        $spent = $row['consumed_at'];
        $copied = !$won && $spent !== null && $spent <= $now - $grace;

        if ($copied) {
            $reported = $this->connection->affectingStatement(
                "UPDATE {$this->table} SET expires_at = ?, revoked_at = COALESCE(revoked_at, ?) WHERE id = ? AND expires_at > ?",
                [$now, $now, $tokenId, $now],
            ) === 1;

            return $reported ? new Redemption($tokenId, $row['identity_id'], $row['identity_type'], $row['device_id'], true, true, $row['expires_at']) : null;
        }

        return $row['revoked_at'] !== null ? null : new Redemption($tokenId, $row['identity_id'], $row['identity_type'], $row['device_id'], false, !$won, $row['expires_at']);
    }

    public function living(string $tokenId, #[SensitiveParameter] string $secretHash, int $now, int $grace): Redemption|null
    {
        $row = $this->row($tokenId, $secretHash, $now);

        if ($row === null || $row['revoked_at'] !== null || ($row['consumed_at'] !== null && $row['consumed_at'] <= $now - $grace)) {
            return null;
        }

        return new Redemption($tokenId, $row['identity_id'], $row['identity_type'], $row['device_id'], false, $row['consumed_at'] !== null, $row['expires_at']);
    }

    public function stands(string $tokenId, int $now): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $tokenId) === 1
            && $this->connection->selectOne("SELECT id FROM {$this->table} WHERE id = ? AND revoked_at IS NULL AND expires_at > ?", [$tokenId, $now]) !== null;
    }

    public function revoke(string $identityId, string $identityType, string|null $deviceId, string|null $butToken, int $now): int
    {
        $revoked = 0;

        foreach ($this->connection->select(
            "SELECT id, identity_id, identity_type, device_id FROM {$this->table} WHERE identity_id = ? AND identity_type = ? AND revoked_at IS NULL",
            [$identityId, $identityType],
        )->all() as $row) {
            $id = self::text($row, 'id');

            if (self::text($row, 'identity_id') !== $identityId || self::text($row, 'identity_type') !== $identityType || $id === $butToken || ($deviceId !== null && self::text($row, 'device_id') !== $deviceId)) {
                continue;
            }

            $revoked += $this->connection->affectingStatement("UPDATE {$this->table} SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL", [$now, $id]);
        }

        return $revoked;
    }

    public function remembered(string $identityId, string $identityType, int $now): array
    {
        $devices = [];

        foreach ($this->connection->select(
            "SELECT identity_id, identity_type, device_id FROM {$this->table} WHERE identity_id = ? AND identity_type = ? AND revoked_at IS NULL AND consumed_at IS NULL AND expires_at > ?",
            [$identityId, $identityType, $now],
        )->all() as $row) {
            if (self::text($row, 'identity_id') === $identityId && self::text($row, 'identity_type') === $identityType) {
                $devices[self::text($row, 'device_id')] = true;
            }
        }

        return array_map(strval(...), array_keys($devices));
    }

    /**
     * @return array{identity_id: string, identity_type: string, device_id: string, consumed_at: int|null, revoked_at: int|null, expires_at: int}|null
     */
    private function row(string $tokenId, #[SensitiveParameter] string $secretHash, int $now): array|null
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $tokenId) !== 1) {
            return null;
        }

        $row = $this->connection->selectOne(
            "SELECT identity_id, identity_type, device_id, secret_hash, consumed_at, revoked_at, expires_at FROM {$this->table} WHERE id = ? AND expires_at > ?",
            [$tokenId, $now],
        );

        if ($row === null || !hash_equals(self::text($row, 'secret_hash'), $secretHash)) {
            return null;
        }

        $consumed = $row['consumed_at'] ?? null;
        $revoked = $row['revoked_at'] ?? null;

        return [
            'identity_id' => self::text($row, 'identity_id'),
            'identity_type' => self::text($row, 'identity_type'),
            'device_id' => self::text($row, 'device_id'),
            'consumed_at' => is_numeric($consumed) ? (int) $consumed : null,
            'revoked_at' => is_numeric($revoked) ? (int) $revoked : null,
            'expires_at' => is_numeric($row['expires_at'] ?? null) ? (int) $row['expires_at'] : 0,
        ];
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }
}
