<?php

declare(strict_types=1);

/**
 * An event cannot be stored, or what was stored is not that event.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Exception;

use Throwable;

final class UnstorableEventException extends EventOutboxException
{
    /**
     * The class cannot be a stored event.
     *
     * @param string $class
     * @param string $reason
     *
     * @return self
     */
    public static function shape(string $class, string $reason): self
    {
        return new self("{$class} cannot be stored: {$reason}.");
    }

    /**
     * The stored text is not an event of the class.
     *
     * @param string $class
     * @param string $reason
     * @param Throwable|null $previous
     *
     * @return self
     */
    public static function payload(string $class, string $reason, Throwable|null $previous = null): self
    {
        return new self("The stored payload is not a {$class}: {$reason}.", 0, $previous);
    }
}
