<?php

declare(strict_types=1);

/**
 * The sign-ins that are standing: opened when a person signs in, checked on every request, ended one by one, by device, or all at once. It keeps only the hash of a session token.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Sessions\Contract;

use PHPdot\Iam\Devices\Device;
use PHPdot\Iam\Sessions\DeviceEntry;
use PHPdot\Iam\Sessions\SessionRecord;
use SensitiveParameter;

interface SessionRegistryInterface
{
    /**
     * Registers a sign-in. It expires after the given seconds without activity, and at its
     * end whatever the activity.
     *
     * @param string $identityId
     * @param string $identityType
     * @param Device $device
     * @param string $sessionToken The session's own token; only its hash is kept
     * @param string $signedInWith How the person proved themselves
     * @param int $seconds
     * @param string $label The name to show for the device
     * @param int|null $endsAt The absolute end; the configured lifetime from now when null
     *
     * @return string The registered session's id
     */
    public function open(string $identityId, string $identityType, Device $device, #[SensitiveParameter] string $sessionToken, string $signedInWith, int $seconds, string $label = '', int|null $endsAt = null): string;

    public function find(string $sessionId): SessionRecord|null;

    /**
     * Whether the session still stands for this identity.
     *
     * @return bool|null Null when it does not stand; true when it stands and its last activity is old enough to be noted again; false when it stands and was noted recently
     */
    public function stands(string $sessionId, string $identityId, string $identityType): bool|null;

    /**
     * Notes activity now and slides the expiry forward, never past the session's end.
     */
    public function seen(string $sessionId, int $seconds): void;

    /**
     * @return bool Whether a standing session was ended
     */
    public function end(string $sessionId, string $reason): bool;

    /**
     * Ends every session of this identity on the device.
     *
     * @return list<string> The ids of the sessions that were ended, for closing what hangs on them
     */
    public function endDevice(string $identityId, string $identityType, string $deviceId, string $reason): array;

    /**
     * Ends every session of this identity but the one named.
     *
     * @return list<string> The ids of the sessions that were ended
     */
    public function endAll(string $identityId, string $identityType, string|null $butSession, string $reason): array;

    /**
     * The devices the identity is signed in on, the asking one first, then the most recently
     * seen. A device named as remembered is listed from its latest session that was not ended,
     * even one that ran out: its browser will be signed back in.
     *
     * @param list<string> $remembered
     *
     * @return list<DeviceEntry>
     */
    public function devices(string $identityId, string $identityType, string $thisDevice, array $remembered = []): array;

    /**
     * Among the sessions named, those that no longer stand — in one question.
     *
     * @param list<string> $sessionIds
     *
     * @return list<string>
     */
    public function ended(array $sessionIds): array;
}
