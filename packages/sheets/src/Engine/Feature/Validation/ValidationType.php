<?php

declare(strict_types=1);

/**
 * The kind of data validation. Values are the OOXML tokens.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Feature\Validation;

enum ValidationType: string
{
    case LIST = 'list';
    case WHOLE_NUMBER = 'whole';
    case DECIMAL = 'decimal';
    case DATE = 'date';
    case TIME = 'time';
    case TEXT_LENGTH = 'textLength';
    case CUSTOM = 'custom';
}
