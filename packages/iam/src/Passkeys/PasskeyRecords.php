<?php

declare(strict_types=1);

/**
 * What phpdot/webauthn keeps its credential records in: the passkey store. A user handle is
 * the identity's type and id, so a record is always somebody's; the holder of a credential is
 * read from its row, never from what an answer claims.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Passkeys;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Iam\Passkeys\Contract\PasskeyStoreInterface;
use PHPdot\WebAuthn\Base64Url;
use PHPdot\WebAuthn\Contract\CredentialRecordRepositoryInterface;
use PHPdot\WebAuthn\Exception\CounterRegressedException;
use PHPdot\WebAuthn\Exception\DuplicateCredentialException;
use Psr\Clock\ClockInterface;
use Throwable;

#[Scoped]
#[Binds(CredentialRecordRepositoryInterface::class)]
final readonly class PasskeyRecords implements CredentialRecordRepositoryInterface
{
    public const string NAME = 'Passkey';

    private const int LONGEST = 64;

    public function __construct(
        private PasskeyStoreInterface $store,
        private ClockInterface $clock,
    ) {}

    /**
     * @return string|null The identity's user handle; null when its type and id do not fit in one
     */
    public static function handle(string $identityId, string $identityType): string|null
    {
        $raw = $identityType . "\0" . $identityId;

        return $identityId === '' || $identityType === '' || str_contains($identityType, "\0") || strlen($raw) > self::LONGEST ? null : Base64Url::encode($raw);
    }

    public function findByCredentialId(string $credentialId): string|null
    {
        return $this->store->found($credentialId)['record'] ?? null;
    }

    public function recordsForUserHandle(string $userHandle): array
    {
        $identity = self::identity($userHandle);

        return $identity === null ? [] : $this->store->records($identity['id'], $identity['type']);
    }

    public function exists(string $credentialId): bool
    {
        return $this->store->found($credentialId) !== null;
    }

    public function save(string $credentialId, string $recordJson, string $userHandle): void
    {
        $record = json_decode($recordJson, true);
        $counter = is_array($record) && is_int($record['counter'] ?? null) ? $record['counter'] : 0;
        $now = $this->clock->now()->getTimestamp();

        if ($this->store->found($credentialId) !== null) {
            if (!$this->store->advance($credentialId, $recordJson, $counter, $now)) {
                throw new CounterRegressedException('A passkey answered with a counter that did not go up.');
            }

            return;
        }

        $identity = self::identity($userHandle);

        if ($identity === null || $this->store->add($identity['id'], $identity['type'], $credentialId, $recordJson, $counter, self::NAME, $now) === null) {
            throw DuplicateCredentialException::for($credentialId);
        }
    }

    /**
     * @return array{id: string, type: string}|null
     */
    private static function identity(string $userHandle): array|null
    {
        try {
            $raw = Base64Url::decode($userHandle);
        } catch (Throwable) {
            return null;
        }

        $parts = explode("\0", $raw, 2);

        return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? ['id' => $parts[1], 'type' => $parts[0]] : null;
    }
}
