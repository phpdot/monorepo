<?php

declare(strict_types=1);

/**
 * Where sign-in codes are kept. No code is stored: a row is the right to answer with the
 * code made from its id, for one waiting sign-in, once, until it runs out.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInCode\Contract;

interface SignInCodeStoreInterface
{
    /**
     * Keeps a new code for the identity. Earlier ones stay good until keepOnly() is called.
     *
     * @param string $marker Names the waiting sign-in the code is for
     * @param int $issuedAt Microseconds since the epoch. The store keeps a later moment when the identity already has
     *                      a code of this one or after it, so a code is always later than those before it
     *
     * @return string The id of the code
     */
    public function issue(string $identityId, string $identityType, string $marker, int $expiresAt, int $issuedAt): string;

    /**
     * Ends every code of the identity that could still be used and is earlier than this one. A later one belongs
     * to a newer send, which ends this one itself.
     */
    public function keepOnly(string $identityId, string $identityType, string $codeId, int $now): void;

    /**
     * Ends one code, unused.
     */
    public function drop(string $codeId, int $now): void;

    /**
     * The latest code of the identity that can still be used.
     *
     * @return array{id: string, marker: string}|null
     */
    public function waiting(string $identityId, string $identityType, int $now): array|null;

    /**
     * Whether that code is the identity's and can still be used.
     */
    public function lives(string $identityId, string $identityType, string $codeId, int $now): bool;

    /**
     * Uses a code up.
     *
     * @return bool False when it was used, ended or ran out meanwhile
     */
    public function spend(string $identityId, string $identityType, string $codeId, int $now): bool;
}
