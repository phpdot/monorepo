<?php

declare(strict_types=1);

/**
 * Credentials that name no account before they are checked, such as a passkey that says who
 * it is for only once it is proven. The engine throttles them under
 * LoginThrottleInterface::NO_ACCOUNT, so they are never counted as one shared account.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication\Contract;

interface NamesNoAccountInterface {}
