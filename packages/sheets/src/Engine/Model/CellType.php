<?php

declare(strict_types=1);

/**
 * The logical type of a cell's value, determining how it is serialized.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Model;

enum CellType: string
{
    case STRING  = 'string';
    case NUMBER  = 'number';
    case DATE    = 'date';
    case BOOL    = 'bool';
    case FORMULA = 'formula';
    case INLINE  = 'inline';
    case ERROR   = 'error';
}
