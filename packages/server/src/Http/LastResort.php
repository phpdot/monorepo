<?php

declare(strict_types=1);

/**
 * Records a throwable that escaped the handler. The answer says nothing of it, so this line is
 * the only place it can be found.
 *
 * It is written through the tracer on the `http` channel. This is the last line of defence, and
 * the tracer may be the very thing that broke: when the tracer is not bound or throws, the line
 * goes to stderr instead. That is the one error_log the packages allow.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Http;

use DateTimeImmutable;
use DateTimeZone;
use PHPdot\Server\Trace\BoundTracer;
use Psr\Container\ContainerInterface;
use Throwable;

final class LastResort
{
    public function __construct(private readonly ContainerInterface $container) {}

    public function record(Throwable $e): void
    {
        $context = [
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ];

        try {
            BoundTracer::of($this->container)->channel('http')->critical('server.unhandled', $context);
        } catch (Throwable) {
            error_log((string) json_encode([
                'timestamp' => new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
                'level_name' => 'CRITICAL',
                'message' => 'server.unhandled',
                'context' => $context,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
        }
    }
}
