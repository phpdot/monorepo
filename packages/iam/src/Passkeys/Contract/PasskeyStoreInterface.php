<?php

declare(strict_types=1);

/**
 * Where passkeys are kept. A credential is held by one identity at a time, its counter never
 * goes back, and a removed passkey stands for nobody.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys\Contract;

use PHPdot\Iam\Passkeys\HeldPasskey;

interface PasskeyStoreInterface
{
    /**
     * @param string $credentialId As the browser names it, base64url
     * @param string $record What the WebAuthn library keeps about it
     *
     * @return string|null The new passkey's id; null when the credential is already held
     */
    public function add(string $identityId, string $identityType, string $credentialId, string $record, int $counter, string $name, int $now): string|null;

    /**
     * @return array{id: string, identityId: string, identityType: string, record: string}|null The held passkey with this credential
     */
    public function found(string $credentialId): array|null;

    /**
     * @return list<string> The records of every passkey the identity holds, oldest first
     */
    public function records(string $identityId, string $identityType): array;

    /**
     * Keeps the record of an answer that stood. The counter must have gone up, or have stayed
     * at zero for an authenticator that keeps none.
     *
     * @return bool False when the counter did not go up; nothing is kept then
     */
    public function advance(string $credentialId, string $record, int $counter, int $now): bool;

    /**
     * @return list<HeldPasskey> Oldest first
     */
    public function held(string $identityId, string $identityType): array;

    public function count(string $identityId, string $identityType): int;

    public function rename(string $identityId, string $identityType, string $passkeyId, string $name): bool;

    /**
     * @param bool $leaveOne Refuse when it is the identity's last passkey; two removals at once never both pass
     *
     * @return bool|null True when removed; false when the identity holds no such passkey; null when it is the last and one must stay
     */
    public function remove(string $identityId, string $identityType, string $passkeyId, int $now, bool $leaveOne): bool|null;
}
