<?php

declare(strict_types=1);

/**
 * Seals the envelope of something that just happened, from what is known about the run it happened in.
 *
 * Whoever raises a background event asks for its envelope here, so the actor and the trace are
 * never passed by hand and never forgotten.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Event;

interface EnvelopeFactoryInterface
{
    /**
     * A new envelope: now, who is running, and the trace they are running in.
     */
    public function seal(): Envelope;
}
