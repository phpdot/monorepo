<?php

declare(strict_types=1);

/**
 * The supported chart kinds.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Feature\Chart;

enum ChartType: string
{
    case BAR = 'bar';
    case BAR_HORIZONTAL = 'barHorizontal';
    case LINE = 'line';
    case PIE = 'pie';
    case AREA = 'area';
    case DOUGHNUT = 'doughnut';
    case SCATTER = 'scatter';
}
