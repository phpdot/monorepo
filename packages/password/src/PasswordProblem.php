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
    case TOO_SHORT = 'too_short';
    case TOO_LONG = 'too_long';
    case WEAK = 'weak';
    case COMMON = 'common';
    case PERSONAL = 'personal';
    case BREACHED = 'breached';
}
