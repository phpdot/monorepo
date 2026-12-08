<?php

declare(strict_types=1);

/**
 * Why a password was not accepted. An application maps each to its own error.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password;

enum PasswordProblem: string
{
    case TooShort = 'too_short';
    case TooLong = 'too_long';
    case Weak = 'weak';
    case Common = 'common';
    case Personal = 'personal';
    case Breached = 'breached';
}
