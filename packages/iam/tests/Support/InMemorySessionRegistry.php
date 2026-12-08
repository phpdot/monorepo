<?php

declare(strict_types=1);

/**
 * The session registry in memory: the reference the database registry is held to.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Tests\Support;

use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Sessions\Contract\SessionRegistryInterface;
use PHPdot\Iam\Sessions\DeviceEntry;
use PHPdot\Iam\Sessions\SessionRecord;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

final class InMemorySessionRegistry implements SessionRegistryInterface
{
    /**
     * @var array<string, array{record: SessionRecord, device: Device, label: string}>
     */
    private array $sessions = [];

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly IamConfig $config,
    ) {}

    public function open(string $identityId, string $identityType, Device $device, #[SensitiveParameter] string $sessionToken, string $signedInWith, int $seconds, string $label = '', int|null $endsAt = null): string
    {
        $now = $this->now();
        $ends = $endsAt ?? $now + $this->config->sessionLifetimeDays * 86400;
        $id = bin2hex(random_bytes(16));

        $this->sessions[$id] = [
            'record' => new SessionRecord($id, $identityId, $identityType, $device->id, hash('sha256', $sessionToken), $signedInWith, $now, min($now + $seconds, $ends), $ends),
            'device' => $device,
            'label' => $label,
        ];

        return $id;
    }

    public function find(string $sessionId): SessionRecord|null
    {
        return $this->sessions[$sessionId]['record'] ?? null;
    }

    public function stands(string $sessionId, string $identityId, string $identityType): bool|null
    {
        $record = $this->find($sessionId);
        $now = $this->now();

        if ($record === null || !$record->alive($now) || $record->identityId !== $identityId || $record->identityType !== $identityType) {
            return null;
        }

        return $record->lastSeenAt < $now - $this->config->sessionTouchSeconds;
    }

    public function seen(string $sessionId, int $seconds): void
    {
        $record = $this->find($sessionId);
        $now = $this->now();

        if ($record !== null && $record->alive($now)) {
            $this->replace($record, lastSeenAt: $now, expiresAt: min($now + $seconds, $record->endsAt));
        }
    }

    public function end(string $sessionId, string $reason): bool
    {
        $record = $this->find($sessionId);

        if ($record === null || $record->revokedAt !== null) {
            return false;
        }

        $this->replace($record, revokedAt: $this->now(), revokedReason: $reason);

        return true;
    }

    public function endDevice(string $identityId, string $identityType, string $deviceId, string $reason): array
    {
        return $this->endWhere(static fn(SessionRecord $one): bool => $one->identityId === $identityId && $one->identityType === $identityType && $one->deviceId === $deviceId, $reason);
    }

    public function endAll(string $identityId, string $identityType, string|null $butSession, string $reason): array
    {
        return $this->endWhere(static fn(SessionRecord $one): bool => $one->identityId === $identityId && $one->identityType === $identityType && $one->id !== $butSession, $reason);
    }

    public function devices(string $identityId, string $identityType, string $thisDevice, array $remembered = []): array
    {
        $now = $this->now();
        $latest = [];

        foreach ($this->sessions as $session) {
            $record = $session['record'];

            if ($record->identityId !== $identityId || $record->identityType !== $identityType || $record->revokedAt !== null || (!$record->alive($now) && !in_array($record->deviceId, $remembered, true))) {
                continue;
            }

            if (!isset($latest[$record->deviceId]) || $latest[$record->deviceId]['record']->lastSeenAt < $record->lastSeenAt) {
                $latest[$record->deviceId] = $session;
            }
        }

        $entries = [];

        foreach ($latest as $session) {
            $device = $session['device'];
            $entries[] = new DeviceEntry($device->id, $session['label'], $device->agent, $session['record']->signedInWith, $device->city, $device->country, $device->ip === '' ? null : $device->ip, max(0, $now - $session['record']->lastSeenAt), $device->id === $thisDevice);
        }

        usort($entries, static fn(DeviceEntry $a, DeviceEntry $b): int => [$b->current, $a->idle, $a->deviceId] <=> [$a->current, $b->idle, $b->deviceId]);

        return $entries;
    }

    public function ended(array $sessionIds): array
    {
        $now = $this->now();

        return array_values(array_filter($sessionIds, fn(string $id): bool => $this->find($id)?->alive($now) !== true));
    }

    /**
     * @param callable(SessionRecord): bool $matches
     *
     * @return list<string>
     */
    private function endWhere(callable $matches, string $reason): array
    {
        $ended = [];

        foreach ($this->sessions as $session) {
            if ($session['record']->revokedAt === null && $matches($session['record'])) {
                $this->replace($session['record'], revokedAt: $this->now(), revokedReason: $reason);
                $ended[] = $session['record']->id;
            }
        }

        return $ended;
    }

    private function replace(SessionRecord $one, int|null $lastSeenAt = null, int|null $expiresAt = null, int|null $revokedAt = null, string|null $revokedReason = null): void
    {
        $this->sessions[$one->id]['record'] = new SessionRecord($one->id, $one->identityId, $one->identityType, $one->deviceId, $one->tokenHash, $one->signedInWith, $lastSeenAt ?? $one->lastSeenAt, $expiresAt ?? $one->expiresAt, $one->endsAt, $revokedAt ?? $one->revokedAt, $revokedReason ?? $one->revokedReason);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
