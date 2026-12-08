<?php

declare(strict_types=1);

/**
 * Passkeys in a database table. A living credential is unique through its key, the counter is
 * compared in the statement that keeps it, and the identity's rows are locked while its last
 * passkey is being decided.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Passkeys\Contract\PasskeyStoreInterface;

#[Scoped]
#[Binds(PasskeyStoreInterface::class)]
final readonly class DatabasePasskeyStore implements PasskeyStoreInterface
{
    private string $table;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $this->table = $config->tablePrefix . 'passkeys';
    }

    public function add(string $identityId, string $identityType, string $credentialId, string $record, int $counter, string $name, int $now): string|null
    {
        $id = bin2hex(random_bytes(16));
        $live = hash('sha256', $credentialId);

        try {
            $this->connection->affectingStatement(
                "INSERT INTO {$this->table} (id, identity_key, identity_id, identity_type, live_key, record, counter, name, added_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$id, self::key($identityId, $identityType), $identityId, $identityType, $live, $record, $counter, $name, $now],
            );
        } catch (QueryException $failure) {
            if ($this->found($credentialId) === null) {
                throw $failure;
            }

            return null;
        }

        return $id;
    }

    public function found(string $credentialId): array|null
    {
        $row = $this->connection->selectOne("SELECT id, identity_id, identity_type, record FROM {$this->table} WHERE live_key = ?", [hash('sha256', $credentialId)]);
        $id = $row['id'] ?? null;
        $identityId = $row['identity_id'] ?? null;
        $identityType = $row['identity_type'] ?? null;
        $record = $row['record'] ?? null;

        return is_string($id) && is_string($identityId) && is_string($identityType) && is_string($record)
            ? ['id' => $id, 'identityId' => $identityId, 'identityType' => $identityType, 'record' => $record]
            : null;
    }

    public function records(string $identityId, string $identityType): array
    {
        $records = [];

        foreach ($this->connection->select("SELECT record FROM {$this->table} WHERE identity_key = ? AND live_key IS NOT NULL ORDER BY added_at, id", [self::key($identityId, $identityType)])->all() as $row) {
            if (is_string($row['record'] ?? null)) {
                $records[] = $row['record'];
            }
        }

        return $records;
    }

    public function advance(string $credentialId, string $record, int $counter, int $now): bool
    {
        return $this->connection->affectingStatement(
            "UPDATE {$this->table} SET record = ?, counter = ?, last_used_at = ? WHERE live_key = ? AND ((counter = 0 AND ? = 0) OR counter < ?)",
            [$record, $counter, $now, hash('sha256', $credentialId), $counter, $counter],
        ) === 1;
    }

    public function held(string $identityId, string $identityType): array
    {
        $held = [];

        foreach ($this->connection->select("SELECT id, name, added_at, last_used_at, record FROM {$this->table} WHERE identity_key = ? AND live_key IS NOT NULL ORDER BY added_at, id", [self::key($identityId, $identityType)])->all() as $row) {
            $id = $row['id'] ?? null;
            $name = $row['name'] ?? null;
            $added = $row['added_at'] ?? null;
            $used = $row['last_used_at'] ?? null;
            $record = is_string($row['record'] ?? null) ? json_decode($row['record'], true) : null;

            if (is_string($id) && is_string($name) && is_numeric($added)) {
                $held[] = new HeldPasskey($id, $name, (int) $added, is_numeric($used) ? (int) $used : null, is_array($record) && ($record['backupStatus'] ?? null) === true);
            }
        }

        return $held;
    }

    public function count(string $identityId, string $identityType): int
    {
        $found = $this->connection->selectOne("SELECT count(*) AS n FROM {$this->table} WHERE identity_key = ? AND live_key IS NOT NULL", [self::key($identityId, $identityType)])['n'] ?? 0;

        return is_numeric($found) ? (int) $found : 0;
    }

    public function rename(string $identityId, string $identityType, string $passkeyId, string $name): bool
    {
        if ($this->connection->selectOne("SELECT id FROM {$this->table} WHERE id = ? AND identity_key = ? AND live_key IS NOT NULL", [$passkeyId, self::key($identityId, $identityType)]) === null) {
            return false;
        }

        $this->connection->affectingStatement("UPDATE {$this->table} SET name = ? WHERE id = ? AND identity_key = ? AND live_key IS NOT NULL", [$name, $passkeyId, self::key($identityId, $identityType)]);

        return true;
    }

    public function remove(string $identityId, string $identityType, string $passkeyId, int $now, bool $leaveOne): bool|null
    {
        $key = self::key($identityId, $identityType);
        $lock = $this->connection->getDriverName() === 'sqlite' ? '' : ' FOR UPDATE';

        return $this->connection->transaction(function () use ($key, $passkeyId, $now, $leaveOne, $lock): bool|null {
            $living = array_column($this->connection->select("SELECT id FROM {$this->table} WHERE identity_key = ? AND live_key IS NOT NULL{$lock}", [$key])->all(), 'id');

            if (!in_array($passkeyId, $living, true)) {
                return false;
            }

            if ($leaveOne && count($living) === 1) {
                return null;
            }

            return $this->connection->affectingStatement("UPDATE {$this->table} SET deleted_at = ?, live_key = NULL WHERE id = ? AND identity_key = ? AND live_key IS NOT NULL", [$now, $passkeyId, $key]) === 1;
        });
    }

    private static function key(string $identityId, string $identityType): string
    {
        return hash('sha256', $identityType . "\0" . $identityId);
    }
}
