<?php

declare(strict_types=1);

/**
 * Has a sign-in code sent to the person it is for. The application implements it: it knows
 * where the person is reached, and how often it is willing to write to them.
 *
 * It is given the id of the code and never the code, so what it queues holds no secret. Whatever
 * writes the message asks SignInCodes::reveal() for the code at that moment.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInCode\Contract;

interface CodeDeliveryInterface
{
    /**
     * @param string $codeId The id of the code, for SignInCodes::reveal()
     * @param int $seconds How long the code can be used
     *
     * @return bool False when it will not be sent; the code is then dropped and an earlier one stays good
     */
    public function deliver(string $identityId, string $identityType, string $codeId, int $seconds): bool;
}
