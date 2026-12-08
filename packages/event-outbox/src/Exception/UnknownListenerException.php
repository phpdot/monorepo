<?php

declare(strict_types=1);

/**
 * A publication names an event or a listener the application does not have as a background pair.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox\Exception;

final class UnknownListenerException extends EventOutboxException
{
    /**
     * @param string $eventType
     *
     * @return self
     */
    public static function notAnEvent(string $eventType): self
    {
        return new self("The publication names '{$eventType}', which is not a background event.");
    }

    /**
     * @param string $listener
     * @param string $eventType
     *
     * @return self
     */
    public static function notAListener(string $listener, string $eventType): self
    {
        return new self("{$listener} is not an enabled async listener of {$eventType}.");
    }

    /**
     * @param string $listener
     *
     * @return self
     */
    public static function notCallable(string $listener): self
    {
        return new self("The listener {$listener} cannot be called.");
    }

    /**
     * @param string $listener
     * @param int $attempts
     *
     * @return self
     */
    public static function attemptsSpent(string $listener, int $attempts): self
    {
        return new self("{$listener} was started {$attempts} times without finishing; its attempts are spent.");
    }
}
