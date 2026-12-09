<?php

declare(strict_types=1);

/**
 * What came of asking to remove a passkey.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SecondStep;

enum PasskeyRemoval
{
    case REMOVED;
    case TURNED_OFF;
    case NO_SUCH_PASSKEY;
    case LAST_WAY_IN;
}
