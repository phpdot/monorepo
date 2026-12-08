<?php

declare(strict_types=1);

/**
 * Answers whether an identity can still sign in without any passkey, such as with a password.
 * When it is bound, a person's last passkey is not removed while the answer is no.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep\Contract;

interface OtherWaysInInterface
{
    public function has(string $identityId, string $identityType): bool;
}
