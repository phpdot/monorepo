<?php

declare(strict_types=1);

/**
 * Known devices in a database table, in plain SQL with the time passed in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Devices;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Contract\KnownDeviceStoreInterface;

#[Scoped]
#[Binds(KnownDeviceStoreInterface::class)]
final readonly class DatabaseKnownDeviceStore implements KnownDeviceStoreInterface
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private string $table;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $this->table = $config->tablePrefix . 'known_devices';
    }

    public function knows(string $identityId, string $identityType, string $deviceId, int $usedSince): bool
    {
        foreach ($this->of($identityId, $identityType) as $row) {
            if ($row['device_id'] === $deviceId && !$row['forgotten'] && $row['used_at'] >= $usedSince) {
                return true;
            }
        }

        return false;
    }

    public function remember(string $identityId, string $identityType, string $deviceId, int $now): void
    {
        $this->put($identityId, $identityType, $deviceId, null, $now, $now, true);
    }

    public function carry(string $from, string $to, string $butIdentityId, string $butIdentityType, int $now): void
    {
        if (preg_match(self::UUID, $from) !== 1 || preg_match(self::UUID, $to) !== 1) {
            return;
        }

        foreach ($this->connection->select("SELECT identity_id, identity_type, created_at, used_at FROM {$this->table} WHERE device_id = ? AND forgotten_at IS NULL", [$from])->all() as $row) {
            $id = self::text($row, 'identity_id');
            $type = self::text($row, 'identity_type');

            if ($id !== $butIdentityId || $type !== $butIdentityType) {
                $this->put($id, $type, $to, $from, $now, self::usedAt($row), false);
            }
        }
    }

    public function forget(string $identityId, string $identityType, string $deviceId, int $now): void
    {
        $rows = $this->of($identityId, $identityType);
        $chain = [$deviceId => true];

        do {
            $grew = false;

            foreach ($rows as $row) {
                $from = $row['carried_from'];

                if ($from !== null && isset($chain[$row['device_id']]) !== isset($chain[$from])) {
                    $chain[$row['device_id']] = true;
                    $chain[$from] = true;
                    $grew = true;
                }
            }
        } while ($grew);

        foreach ($rows as $row) {
            if (isset($chain[$row['device_id']]) && !$row['forgotten']) {
                $this->connection->affectingStatement("UPDATE {$this->table} SET forgotten_at = ? WHERE id = ?", [$now, $row['id']]);
            }
        }
    }

    public function forgetAll(string $identityId, string $identityType, string|null $butDevice, int $now): void
    {
        foreach ($this->of($identityId, $identityType) as $row) {
            if ($row['device_id'] !== $butDevice && !$row['forgotten']) {
                $this->connection->affectingStatement("UPDATE {$this->table} SET forgotten_at = ? WHERE id = ?", [$now, $row['id']]);
            }
        }
    }

    /**
     * One row for an identity and a device. Two sign-ins at the same moment may both find none;
     * the second finds the first's row there and keeps it.
     */
    private function put(string $identityId, string $identityType, string $deviceId, string|null $from, int $now, int $usedAt, bool $revive): void
    {
        if (preg_match(self::UUID, $deviceId) !== 1) {
            return;
        }

        foreach ($this->of($identityId, $identityType) as $row) {
            if ($row['device_id'] !== $deviceId) {
                continue;
            }

            if ($revive) {
                $this->connection->affectingStatement("UPDATE {$this->table} SET forgotten_at = NULL, used_at = ? WHERE id = ?", [$usedAt, $row['id']]);
            }

            return;
        }

        $this->connection->table($this->table)->insertOrIgnore([
            'id' => bin2hex(random_bytes(16)),
            'identity_id' => $identityId,
            'identity_type' => $identityType,
            'device_id' => $deviceId,
            'carried_from' => $from,
            'created_at' => $now,
            'used_at' => $usedAt,
        ]);
    }

    /**
     * @return list<array{id: string, device_id: string, carried_from: string|null, forgotten: bool, used_at: int}>
     */
    private function of(string $identityId, string $identityType): array
    {
        $rows = [];

        foreach ($this->connection->select(
            "SELECT id, identity_id, identity_type, device_id, carried_from, created_at, used_at, forgotten_at FROM {$this->table} WHERE identity_id = ? AND identity_type = ?",
            [$identityId, $identityType],
        )->all() as $row) {
            if (self::text($row, 'identity_id') !== $identityId || self::text($row, 'identity_type') !== $identityType) {
                continue;
            }

            $from = self::text($row, 'carried_from');
            $rows[] = ['id' => self::text($row, 'id'), 'device_id' => self::text($row, 'device_id'), 'carried_from' => $from === '' ? null : $from, 'forgotten' => ($row['forgotten_at'] ?? null) !== null, 'used_at' => self::usedAt($row)];
        }

        return $rows;
    }

    /**
     * When the device was last used; a row from before it was kept counts from when it was made.
     *
     * @param array<array-key, mixed> $row
     */
    private static function usedAt(array $row): int
    {
        $used = $row['used_at'] ?? null;
        $made = $row['created_at'] ?? null;

        return is_numeric($used) ? (int) $used : (is_numeric($made) ? (int) $made : 0);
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
