<?php

declare(strict_types=1);

/**
 * A conditional-formatting icon set — the complete ECMA-376 `ST_IconSetType` set.
 * The value is the OOXML token; its leading digit is the number of icons (and
 * evenly-spaced percentage thresholds).
 *
 * (The Excel-2010 sets 3Stars/3Triangles/5Boxes use a separate `x14` extension
 * markup and are out of scope here.)
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Sheets\Engine\Feature\Validation;

enum IconSet: string
{
    case THREE_ARROWS = '3Arrows';
    case THREE_ARROWS_GRAY = '3ArrowsGray';
    case THREE_FLAGS = '3Flags';
    case THREE_TRAFFIC_LIGHTS = '3TrafficLights1';
    case THREE_TRAFFIC_LIGHTS_RIMMED = '3TrafficLights2';
    case THREE_SIGNS = '3Signs';
    case THREE_SYMBOLS = '3Symbols';
    case THREE_SYMBOLS_UNCIRCLED = '3Symbols2';

    case FOUR_ARROWS = '4Arrows';
    case FOUR_ARROWS_GRAY = '4ArrowsGray';
    case FOUR_RED_TO_BLACK = '4RedToBlack';
    case FOUR_RATING = '4Rating';
    case FOUR_TRAFFIC_LIGHTS = '4TrafficLights';

    case FIVE_ARROWS = '5Arrows';
    case FIVE_ARROWS_GRAY = '5ArrowsGray';
    case FIVE_QUARTERS = '5Quarters';
    case FIVE_RATING = '5Rating';
}
