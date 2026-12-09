<?php

declare(strict_types=1);

/**
 * A cell border line style. Values are the OOXML tokens.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Model;

enum BorderStyle: string
{
    case THIN = 'thin';
    case MEDIUM = 'medium';
    case THICK = 'thick';
    case DASHED = 'dashed';
    case DOTTED = 'dotted';
    case DOUBLE = 'double';
}
