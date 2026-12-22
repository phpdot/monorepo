<?php

declare(strict_types=1);

/**
 * A change source that can hand over, in one go, every message already waiting: the consumer may then fold several
 * changes of one row into its newest state before telling anyone, instead of telling each in turn. A batch is never
 * held back to grow: it is what had arrived when the last one was settled.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Cdc;

interface ChangeBatchSourceInterface extends ChangeSourceInterface
{
    /**
     * Hands the waiting change messages to the handler, at most `$most` at a time and in commit
     * order, and returns only when the source itself ends the stream. Every message of a batch is
     * settled once its handler returns.
     *
     * @param callable(list<string>): void $handler Receives the message bodies of one batch
     * @param int $most The largest batch
     *
     * @return void
     */
    public function consumeBatches(callable $handler, int $most): void;
}
