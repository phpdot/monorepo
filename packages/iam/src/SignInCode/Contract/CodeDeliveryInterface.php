<?php

declare(strict_types=1);

/**
 * Brings a sign-in code to the person it is for. The application implements it: it knows
 * where the person is reached, and how often it is willing to write to them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInCode\Contract;

use PHPdot\Contracts\Security\Secret;

interface CodeDeliveryInterface
{
    /**
     * @param Secret $code The code, as the person will type it
     * @param int $seconds How long the code can be used
     *
     * @return bool False when it was not sent; the code is then dropped and an earlier one stays good
     */
    public function deliver(string $identityId, string $identityType, Secret $code, int $seconds): bool;
}
