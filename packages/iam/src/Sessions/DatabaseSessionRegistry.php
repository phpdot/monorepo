<?php

declare(strict_types=1);

/**
 * The session registry in a database table. Every statement is plain SQL with the time passed in, so it reads the same on every driver and joins whatever transaction the caller has open.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

#[Scoped]
#[Binds(SessionRegistryInterface::class)]
final readonly class DatabaseSessionRegistry implements SessionRegistryInterface
{
    private string $table;

    public function __construct(
        private DatabaseConnection $connection,
        private ClockInterface $clock,
        private IamConfig $config,
    ) {
        $this->table = $config->tablePrefix . 'sessions';
    }

    public function open(string $identityId, string $identityType, Device $device, #[SensitiveParameter] string $sessionToken, string $signedInWith, int $seconds, string $label = '', int|null $endsAt = null): string
    {
        $now = $this->now();
        $ends = $endsAt ?? $now + $this->config->sessionLifetimeDays * 86400;
        $id = bin2hex(random_bytes(16));

        $this->connection->affectingStatement(
            "INSERT INTO {$this->table} (id, token_hash, identity_id, identity_type, device_id, signed_in_with, ip, city, country, agent, device_label, created_at, last_seen_at, expires_at, ends_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$id, hash('sha256', $sessionToken), $identityId, $identityType, $device->id, $signedInWith, $device->ip === '' ? null : $device->ip, $device->city, $device->country, mb_substr($device->agent, 0, 500), mb_substr($label, 0, 191), $now, $now, min($now + $seconds, $ends), $ends],
        );

        return $id;
    }

    public function find(string $sessionId): SessionRecord|null
    {
        $row = self::shaped($sessionId) ? $this->connection->selectOne("SELECT * FROM {$this->table} WHERE id = ?", [$sessionId]) : null;

        return $row === null ? null : self::record($row);
    }

    public function stands(string $sessionId, string $identityId, string $identityType): bool|null
    {
        $now = $this->now();
        $record = $this->find($sessionId);

        if ($record === null || !$record->alive($now) || $record->identityId !== $identityId || $record->identityType !== $identityType) {
            return null;
        }

        return $record->lastSeenAt < $now - $this->config->sessionTouchSeconds;
    }

    public function seen(string $sessionId, int $seconds): void
    {
        $now = $this->now();

        if (!self::shaped($sessionId)) {
            return;
        }

        $this->connection->affectingStatement(
            "UPDATE {$this->table} SET last_seen_at = ?, expires_at = CASE WHEN ends_at < ? THEN ends_at ELSE ? END WHERE id = ? AND revoked_at IS NULL AND expires_at > ?",
            [$now, $now + $seconds, $now + $seconds, $sessionId, $now],
        );
    }

    public function end(string $sessionId, string $reason): bool
    {
        return self::shaped($sessionId) && $this->connection->affectingStatement(
            "UPDATE {$this->table} SET revoked_at = ?, revoked_reason = ? WHERE id = ? AND revoked_at IS NULL",
            [$this->now(), mb_substr($reason, 0, 64), $sessionId],
        ) === 1;
    }

    public function endDevice(string $identityId, string $identityType, string $deviceId, string $reason): array
    {
        return $this->endEach(
            self::exactly(
                $this->connection->select("SELECT id, identity_id, identity_type, device_id FROM {$this->table} WHERE identity_id = ? AND identity_type = ? AND device_id = ? AND revoked_at IS NULL", [$identityId, $identityType, $deviceId])->all(),
                ['identity_id' => $identityId, 'identity_type' => $identityType, 'device_id' => $deviceId],
            ),
            $reason,
        );
    }

    public function endAll(string $identityId, string $identityType, string|null $butSession, string $reason): array
    {
        return $this->endEach(
            self::exactly(
                $this->connection->select("SELECT id, identity_id, identity_type FROM {$this->table} WHERE identity_id = ? AND identity_type = ? AND revoked_at IS NULL AND id <> ?", [$identityId, $identityType, $butSession ?? ''])->all(),
                ['identity_id' => $identityId, 'identity_type' => $identityType],
            ),
            $reason,
        );
    }

    public function devices(string $identityId, string $identityType, string $thisDevice, array $remembered = []): array
    {
        $now = $this->now();
        $rows = self::exactly($this->connection->select(
            "SELECT identity_id, identity_type, device_id, device_label, agent, signed_in_with, city, country, ip, last_seen_at, expires_at FROM {$this->table}
             WHERE identity_id = ? AND identity_type = ? AND revoked_at IS NULL ORDER BY last_seen_at DESC, id",
            [$identityId, $identityType],
        )->all(), ['identity_id' => $identityId, 'identity_type' => $identityType]);
        $entries = [];

        foreach ($rows as $row) {
            $device = self::text($row, 'device_id');

            if (isset($entries[$device]) || (self::number($row, 'expires_at') <= $now && !in_array($device, $remembered, true))) {
                continue;
            }

            $entries[$device] = new DeviceEntry(
                deviceId: $device,
                label: self::text($row, 'device_label'),
                agent: self::text($row, 'agent'),
                signedInWith: self::text($row, 'signed_in_with'),
                city: is_string($row['city'] ?? null) ? $row['city'] : null,
                country: is_string($row['country'] ?? null) ? trim($row['country']) : null,
                ip: is_string($row['ip'] ?? null) ? $row['ip'] : null,
                idle: max(0, $now - self::number($row, 'last_seen_at')),
                current: $device === $thisDevice,
            );
        }

        $entries = array_values($entries);
        usort($entries, static fn(DeviceEntry $a, DeviceEntry $b): int => [$b->current, $a->idle, $a->deviceId] <=> [$a->current, $b->idle, $b->deviceId]);

        return $entries;
    }

    public function ended(array $sessionIds): array
    {
        $asked = array_values(array_filter($sessionIds, self::shaped(...)));

        if ($asked === []) {
            return $sessionIds;
        }

        $standing = [];
        $marks = implode(', ', array_fill(0, count($asked), '?'));

        foreach ($this->connection->select("SELECT id FROM {$this->table} WHERE id IN ({$marks}) AND revoked_at IS NULL AND expires_at > ?", [...$asked, $this->now()])->all() as $row) {
            $standing[self::text($row, 'id')] = true;
        }

        return array_values(array_filter($sessionIds, static fn(string $id): bool => !isset($standing[$id])));
    }

    /**
     * A database may compare text without regard to letter case; the registry never does. The
     * rows whose columns are exactly the values asked for.
     *
     * @param array<array-key, array<array-key, mixed>> $rows
     * @param array<string, string> $columns
     *
     * @return list<array<array-key, mixed>>
     */
    private static function exactly(array $rows, array $columns): array
    {
        return array_values(array_filter($rows, static function (array $row) use ($columns): bool {
            foreach ($columns as $column => $value) {
                if (self::text($row, $column) !== $value) {
                    return false;
                }
            }

            return true;
        }));
    }

    private static function shaped(string $sessionId): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $sessionId) === 1;
    }

    /**
     * @param array<array-key, array<array-key, mixed>> $rows
     *
     * @return list<string>
     */
    private function endEach(array $rows, string $reason): array
    {
        $ended = [];

        foreach ($rows as $row) {
            $id = self::text($row, 'id');

            if ($this->end($id, $reason)) {
                $ended[] = $id;
            }
        }

        return $ended;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function record(array $row): SessionRecord
    {
        $revoked = $row['revoked_at'] ?? null;
        $reason = $row['revoked_reason'] ?? null;

        return new SessionRecord(
            id: self::text($row, 'id'),
            identityId: self::text($row, 'identity_id'),
            identityType: self::text($row, 'identity_type'),
            deviceId: self::text($row, 'device_id'),
            tokenHash: self::text($row, 'token_hash'),
            signedInWith: self::text($row, 'signed_in_with'),
            lastSeenAt: self::number($row, 'last_seen_at'),
            expiresAt: self::number($row, 'expires_at'),
            endsAt: self::number($row, 'ends_at'),
            revokedAt: is_numeric($revoked) ? (int) $revoked : null,
            revokedReason: is_string($reason) ? $reason : null,
        );
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function number(array $row, string $column): int
    {
        $value = $row[$column] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
