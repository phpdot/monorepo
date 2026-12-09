<?php

declare(strict_types=1);

/**
 * An event a listener may handle in the background. It carries the envelope, whose id is what
 * makes each listener run once for it. Its constructor parameters are its data: they are what is stored.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

interface AsyncEventInterface
{
    public Envelope $envelope { get; }
}
