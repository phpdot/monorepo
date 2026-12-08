<?php

declare(strict_types=1);

/**
 * Owns the W3C trace context of a request, both ways: continues the trace the caller sent,
 * or starts one, runs everything inside its root span, and names that span on the response.
 * First in the pipeline, so every other middleware runs inside the trace.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Logs\TraceKernel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class TraceparentMiddleware implements MiddlewareInterface
{
    public function __construct(
        private TraceKernel $kernel,
        private TracerInterface $tracer,
    ) {}

    /**
     * The identifier is read as soon as the root span opens, before any inner work: a span
     * left open by the handler can then never be the one the response names.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $traceparent = $request->getHeaderLine('traceparent');
        $tracestate = $request->getHeaderLine('tracestate');

        return $this->kernel->handle(
            $request->getMethod() . ' ' . $request->getUri()->getPath(),
            function () use ($request, $handler): ResponseInterface {
                $root = $this->tracer->context()->toTraceparent();

                return $handler->handle($request)->withHeader('traceparent', $root);
            },
            $traceparent === '' ? null : $traceparent,
            $tracestate === '' ? null : $tracestate,
        );
    }
}
