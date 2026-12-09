<?php

declare(strict_types=1);

/**
 * Turns a background event into the text a publication stores, and back.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

use Throwable;

interface EventSerializerInterface
{
    /**
     * The event as text.
     *
     * @param AsyncEventInterface $event
     *
     * @throws Throwable When the event holds something that cannot be stored
     *
     * @return string
     */
    public function serialize(AsyncEventInterface $event): string;

    /**
     * The event of that class, rebuilt from its text.
     *
     * @param string $class
     * @param string $payload
     *
     * @throws Throwable When the class is not a background event or the text is not one of it
     *
     * @return AsyncEventInterface
     */
    public function deserialize(string $class, string $payload): AsyncEventInterface;

    /**
     * Check, without an event at hand, that events of that class can be stored and rebuilt.
     *
     * @param string $class
     *
     * @throws Throwable When they cannot, saying why
     *
     * @return void
     */
    public function validate(string $class): void;
}
