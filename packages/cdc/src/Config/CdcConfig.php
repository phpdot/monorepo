<?php

declare(strict_types=1);

/**
 * When a change is too old to be told as it was, and for how long a row told late stays told.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Config;

use PHPdot\Cdc\Exception\InvalidConfigurationException;
use PHPdot\Container\Attribute\Config;

#[Config('cdc')]
final readonly class CdcConfig
{
    /**
     * @param int $staleAfterSeconds Seconds after its commit a change is still told as it was
     * @param int $coalesceSeconds Seconds a row told late stays told: a later late change to it within them is not told again
     */
    public function __construct(
        public int $staleAfterSeconds = 60,
        public int $coalesceSeconds = 15,
    ) {
        if ($staleAfterSeconds < 1) {
            throw InvalidConfigurationException::forField('staleAfterSeconds', 'it must be at least 1');
        }

        if ($coalesceSeconds < 0) {
            throw InvalidConfigurationException::forField('coalesceSeconds', 'it must be zero or more');
        }
    }
}
