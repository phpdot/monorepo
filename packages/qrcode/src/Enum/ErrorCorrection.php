<?php

declare(strict_types=1);

/**
 * Error-correction level — how much of the symbol can be recovered if damaged.
 *
 * Higher levels survive more damage at the cost of a denser symbol (fewer data
 * codewords per version, so larger or more versions for the same payload).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\QrCode\Enum;

enum ErrorCorrection: string
{
    case LOW = 'L';
    case MEDIUM = 'M';
    case QUARTILE = 'Q';
    case HIGH = 'H';

    /**
     * Approximate fraction of the symbol that can be restored at this level.
     *
     * @return float
     */
    public function recoveryRate(): float
    {
        return match ($this) {
            self::LOW => 0.07,
            self::MEDIUM => 0.15,
            self::QUARTILE => 0.25,
            self::HIGH => 0.30,
        };
    }
}
