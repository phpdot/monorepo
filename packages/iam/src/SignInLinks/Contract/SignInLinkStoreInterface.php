<?php

declare(strict_types=1);

/**
 * Where the links between provider accounts and identities are kept. An account is its
 * provider and its subject, matched exactly, and has one owner.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInLinks\Contract;

use PHPdot\Iam\SignInLinks\SignInLink;

interface SignInLinkStoreInterface
{
    /**
     * @return array{id: string, type: string}|null The identity the account signs in
     */
    public function owner(string $provider, string $subject): array|null;

    /**
     * @return bool False when the account already has an owner, whoever it is
     */
    public function attach(string $identityId, string $identityType, string $provider, string $subject, string|null $email, string $name, string|null $avatar, int $now): bool;

    public function used(string $provider, string $subject, int $now): void;

    /**
     * @return list<SignInLink> The identity's links, oldest first
     */
    public function held(string $identityId, string $identityType): array;
}
