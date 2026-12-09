<?php

declare(strict_types=1);

/**
 * Horizontal cell text alignment. Values are the OOXML tokens.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Model;

enum HorizontalAlign: string
{
    case LEFT = 'left';
    case CENTER = 'center';
    case RIGHT = 'right';
    case FILL = 'fill';
    case JUSTIFY = 'justify';
}
