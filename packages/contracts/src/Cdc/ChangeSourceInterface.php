<?php

declare(strict_types=1);

/**
 * Where database changes come from: a stream of change messages, each handed over as its raw
 * body, one at a time and in commit order. Reading and judging a message is the consumer's job.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Cdc;

interface ChangeSourceInterface
{
    /**
     * Hands every change message to the handler, one at a time, and returns only when the
     * source itself ends the stream. A message is settled once its handler returns.
     *
     * @param callable(string): void $handler Receives the message body
     *
     * @return void
     */
    public function consume(callable $handler): void;
}
