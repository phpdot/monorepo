<?php

declare(strict_types=1);

/**
 * Where second factors are kept: one authenticator app per identity, sealed, and its backup
 * codes as hashes. Every write that decides something is one conditional statement, so two
 * requests racing never both win.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep\Contract;

use PHPdot\Iam\SecondStep\SecondStepState;
use SensitiveParameter;

interface SecondFactorStoreInterface
{
    /**
     * Keeps a new app's sealed secret, waiting for its first code. An earlier one still
     * waiting is dropped.
     *
     * @return bool False when an app is already on
     */
    public function begin(string $identityId, string $identityType, #[SensitiveParameter] string $sealed, int $now): bool;

    /**
     * The sealed secret of the app that is on, or of the one waiting for its first code.
     */
    public function sealed(string $identityId, string $identityType, bool $confirmed): string|null;

    /**
     * Takes a time step: it is recorded, and neither it nor an earlier one is taken again.
     * The first one confirms the waiting app.
     *
     * @param bool $first Whether the app waiting for its first code is meant, or the one that is on
     *
     * @return bool False when there is no such app or the step is not later than the last one taken
     */
    public function take(string $identityId, string $identityType, int $step, bool $first, int $now): bool;

    /**
     * Removes the app, on or waiting.
     *
     * @return bool False when there was none
     */
    public function remove(string $identityId, string $identityType, int $now): bool;

    public function state(string $identityId, string $identityType): SecondStepState;

    /**
     * Ends every unused backup code and keeps these in their place.
     *
     * @param list<string> $hashes
     */
    public function replaceCodes(string $identityId, string $identityType, #[SensitiveParameter] array $hashes, int $now): void;

    /**
     * @return array<string, string> The hashes of the codes that can still be used, by code id
     */
    public function liveCodes(string $identityId, string $identityType): array;

    /**
     * Uses one backup code up.
     *
     * @return bool False when it was used or ended meanwhile
     */
    public function spendCode(string $codeId, int $now): bool;

    /**
     * Ends every unused backup code.
     */
    public function revokeCodes(string $identityId, string $identityType, int $now): void;
}
