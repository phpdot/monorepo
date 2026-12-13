<?php

declare(strict_types=1);

/**
 * The application's outbound HTTP timeouts: every call to another service connects, waits and finishes within them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpClient;

use InvalidArgumentException;
use PHPdot\Container\Attribute\Config;

#[Config('http-client')]
final readonly class HttpClientConfig
{
    /**
     * @param float $connectTimeout Seconds to open the connection, TLS included
     * @param float $idleTimeout Seconds a response may stay silent before the call fails
     * @param float $maxDuration Seconds the whole call may take, body included
     *
     * @throws InvalidArgumentException When a timeout is not above zero: a call with no limit can hang a worker
     */
    public function __construct(
        public float $connectTimeout = 10.0,
        public float $idleTimeout = 30.0,
        public float $maxDuration = 60.0,
    ) {
        foreach (['connectTimeout' => $connectTimeout, 'idleTimeout' => $idleTimeout, 'maxDuration' => $maxDuration] as $name => $seconds) {
            if ($seconds <= 0) {
                throw new InvalidArgumentException("config/http-client.php: '{$name}' must be above zero; a call with no limit can hang a worker.");
            }
        }
    }
}
