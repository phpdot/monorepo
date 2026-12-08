<?php

declare(strict_types=1);

/**
 * A configuration value the package cannot work with.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Exception;

final class InvalidConfigurationException extends EventOutboxException
{
    /**
     * @param string $field
     * @param string $reason
     *
     * @return self
     */
    public static function forField(string $field, string $reason): self
    {
        return new self("event-outbox.{$field} is invalid: {$reason}.");
    }
}
