<?php

declare(strict_types=1);

/**
 * Comparison operator for a numeric/date/text-length data validation. Values are
 * the OOXML tokens.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Feature\Validation;

enum ValidationOperator: string
{
    case BETWEEN = 'between';
    case NOT_BETWEEN = 'notBetween';
    case EQUAL = 'equal';
    case NOT_EQUAL = 'notEqual';
    case GREATER_THAN = 'greaterThan';
    case LESS_THAN = 'lessThan';
    case GREATER_THAN_OR_EQUAL = 'greaterThanOrEqual';
    case LESS_THAN_OR_EQUAL = 'lessThanOrEqual';
}
