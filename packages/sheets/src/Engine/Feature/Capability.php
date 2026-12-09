<?php

declare(strict_types=1);

/**
 * A feature a codec may or may not be able to serialize.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Feature;

enum Capability: string
{
    case STYLES = 'styles';
    case CHARTS = 'charts';
    case IMAGES = 'images';
    case CONDITIONAL_FORMATTING = 'conditional_formatting';
    case DATA_VALIDATION = 'data_validation';
}
