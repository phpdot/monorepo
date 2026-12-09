<?php

declare(strict_types=1);

/**
 * Where data labels sit relative to their point. Values are the OOXML `dLblPos`
 * tokens. (Not every position is valid for every chart type — e.g. bars accept
 * center/inside/outside-end, pies accept center/inside-end/outside-end/best-fit.)
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Feature\Chart;

enum DataLabelPosition: string
{
    case CENTER = 'ctr';
    case INSIDE_END = 'inEnd';
    case INSIDE_BASE = 'inBase';
    case OUTSIDE_END = 'outEnd';
    case BEST_FIT = 'bestFit';
}
