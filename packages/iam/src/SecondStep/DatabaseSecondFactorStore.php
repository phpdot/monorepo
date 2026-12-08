<?php

declare(strict_types=1);

/**
 * Second factors in two tables of any database phpdot/database speaks. Rows are found by a
 * hash of the identity's type and id, so an id is matched exactly whatever the database's
 * collation; the same hash is unique while an app lives, which is what allows one per identity.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SecondStep\Contract\SecondFactorStoreInterface;
use SensitiveParameter;

#[Scoped]
#[Binds(SecondFactorStoreInterface::class)]
final readonly class DatabaseSecondFactorStore implements SecondFactorStoreInterface
{
    private string $apps;

    private string $codes;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $this->apps = $config->tablePrefix . 'totp';
        $this->codes = $config->tablePrefix . 'backup_codes';
    }

    public function begin(string $identityId, string $identityType, #[SensitiveParameter] string $sealed, int $now): bool
    {
        $key = self::key($identityId, $identityType);

        try {
            return $this->connection->transaction(function () use ($identityId, $identityType, $sealed, $now, $key): bool {
                $this->connection->affectingStatement(
                    "UPDATE {$this->apps} SET deleted_at = ?, live_key = NULL WHERE live_key = ? AND confirmed_at IS NULL",
                    [$now, $key],
                );

                if ($this->connection->selectOne("SELECT id FROM {$this->apps} WHERE live_key = ?", [$key]) !== null) {
                    return false;
                }

                $this->connection->affectingStatement(
                    "INSERT INTO {$this->apps} (id, identity_id, identity_type, live_key, secret, created_at) VALUES (?, ?, ?, ?, ?, ?)",
                    [bin2hex(random_bytes(16)), $identityId, $identityType, $key, $sealed, $now],
                );

                return true;
            });
        } catch (QueryException $failure) {
            if ($this->connection->selectOne("SELECT id FROM {$this->apps} WHERE live_key = ?", [$key]) === null) {
                throw $failure;
            }

            return false;
        }
    }

    public function sealed(string $identityId, string $identityType, bool $confirmed): string|null
    {
        $is = $confirmed ? 'IS NOT NULL' : 'IS NULL';
        $found = $this->connection->selectOne("SELECT secret FROM {$this->apps} WHERE live_key = ? AND confirmed_at {$is}", [self::key($identityId, $identityType)]);
        $sealed = $found['secret'] ?? null;

        return is_string($sealed) && $sealed !== '' ? $sealed : null;
    }

    public function take(string $identityId, string $identityType, int $step, bool $first, int $now): bool
    {
        $is = $first ? 'IS NULL' : 'IS NOT NULL';

        return $this->connection->affectingStatement(
            "UPDATE {$this->apps} SET last_used_step = ?, confirmed_at = COALESCE(confirmed_at, ?)
             WHERE live_key = ? AND confirmed_at {$is} AND (last_used_step IS NULL OR last_used_step < ?)",
            [$step, $now, self::key($identityId, $identityType), $step],
        ) === 1;
    }

    public function remove(string $identityId, string $identityType, int $now): bool
    {
        return $this->connection->affectingStatement(
            "UPDATE {$this->apps} SET deleted_at = ?, live_key = NULL WHERE live_key = ?",
            [$now, self::key($identityId, $identityType)],
        ) === 1;
    }

    public function state(string $identityId, string $identityType): SecondStepState
    {
        $key = self::key($identityId, $identityType);
        $app = $this->connection->selectOne("SELECT confirmed_at, last_used_step FROM {$this->apps} WHERE live_key = ? AND confirmed_at IS NOT NULL", [$key]);
        $since = $app['confirmed_at'] ?? null;

        return new SecondStepState(
            is_numeric($since) ? (int) $since : null,
            is_numeric($since) && is_numeric($app['last_used_step'] ?? null),
            count($this->liveCodes($identityId, $identityType)),
        );
    }

    public function replaceCodes(string $identityId, string $identityType, #[SensitiveParameter] array $hashes, int $now): void
    {
        $key = self::key($identityId, $identityType);
        $batch = bin2hex(random_bytes(16));

        $this->connection->transaction(function () use ($identityId, $identityType, $hashes, $now, $key, $batch): void {
            $this->connection->affectingStatement("UPDATE {$this->codes} SET revoked_at = ? WHERE identity_key = ? AND used_at IS NULL AND revoked_at IS NULL", [$now, $key]);

            foreach ($hashes as $hash) {
                $this->connection->affectingStatement(
                    "INSERT INTO {$this->codes} (id, identity_key, identity_id, identity_type, batch_id, code_hash, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [bin2hex(random_bytes(16)), $key, $identityId, $identityType, $batch, $hash, $now],
                );
            }
        });
    }

    public function liveCodes(string $identityId, string $identityType): array
    {
        $codes = [];

        foreach ($this->connection->select(
            "SELECT id, code_hash FROM {$this->codes} WHERE identity_key = ? AND used_at IS NULL AND revoked_at IS NULL",
            [self::key($identityId, $identityType)],
        )->all() as $row) {
            $id = $row['id'] ?? null;
            $hash = $row['code_hash'] ?? null;

            if (is_string($id) && is_string($hash)) {
                $codes[$id] = $hash;
            }
        }

        return $codes;
    }

    public function spendCode(string $codeId, int $now): bool
    {
        return $this->connection->affectingStatement(
            "UPDATE {$this->codes} SET used_at = ? WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL",
            [$now, $codeId],
        ) === 1;
    }

    public function revokeCodes(string $identityId, string $identityType, int $now): void
    {
        $this->connection->affectingStatement(
            "UPDATE {$this->codes} SET revoked_at = ? WHERE identity_key = ? AND used_at IS NULL AND revoked_at IS NULL",
            [$now, self::key($identityId, $identityType)],
        );
    }

    private static function key(string $identityId, string $identityType): string
    {
        return hash('sha256', $identityType . "\0" . $identityId);
    }
}
