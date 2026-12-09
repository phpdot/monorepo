<?php

declare(strict_types=1);

/**
 * Comparison operators for a `cellIs` conditional-formatting rule. Values are the
 * OOXML operator tokens.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Feature\Validation;

enum CfOperator: string
{
    case GREATER_THAN = 'greaterThan';
    case LESS_THAN = 'lessThan';
    case GREATER_THAN_OR_EQUAL = 'greaterThanOrEqual';
    case LESS_THAN_OR_EQUAL = 'lessThanOrEqual';
    case EQUAL = 'equal';
    case NOT_EQUAL = 'notEqual';
    case BETWEEN = 'between';
    case NOT_BETWEEN = 'notBetween';
}
