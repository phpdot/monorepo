<?php

declare(strict_types=1);

/**
 * Vertical cell text alignment. Values are the OOXML tokens.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Model;

enum VerticalAlign: string
{
    case TOP = 'top';
    case CENTER = 'center';
    case BOTTOM = 'bottom';
}
