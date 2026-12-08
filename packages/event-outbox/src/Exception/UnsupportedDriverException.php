<?php

declare(strict_types=1);

/**
 * The database driver is not one the publication store speaks.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Exception;

final class UnsupportedDriverException extends EventOutboxException
{
    /**
     * @param string $driver
     *
     * @return self
     */
    public static function forDriver(string $driver): self
    {
        return new self("The publication store supports mysql, pgsql and sqlite; '{$driver}' is not one of them.");
    }
}
