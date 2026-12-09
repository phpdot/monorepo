<?php

declare(strict_types=1);

/**
 * Runs one unit of work as its own trace, or as the continuation of a trace it was handed.
 *
 * What starts a unit of work that no request started — a queued listener, a drained change,
 * a socket message — asks for this, so the trace that began in the request goes on there.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Logs;

interface TraceKernelInterface
{
    /**
     * Run the work inside a root span and end every span it left open.
     *
     * A valid `traceparent` is continued: the same trace id, the handed span as the parent.
     * A missing or malformed one starts a fresh trace and never throws. Whatever the work
     * throws is thrown again after the span is marked failed.
     *
     * @template T
     *
     * @param string $name The unit of work
     * @param callable(): T $work
     * @param string|null $traceparent The W3C `traceparent` the work was handed
     * @param string|null $tracestate The W3C `tracestate` that came with it
     *
     * @return T
     */
    public function handle(string $name, callable $work, string|null $traceparent = null, string|null $tracestate = null): mixed;
}
