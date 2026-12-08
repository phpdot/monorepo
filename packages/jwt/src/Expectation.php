<?php

declare(strict_types=1);

/**
 * What a token's claims must say to be accepted.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt;

final readonly class Expectation
{
    /**
     * @param list<string> $issuers The issuers accepted, exactly as the token writes them
     * @param string $audience Who the token must be for
     * @param string|null $nonce The nonce the token must carry; none is asked for when null
     * @param int $leeway Seconds of clock difference forgiven on expiry and not-before
     */
    public function __construct(
        public array $issuers,
        public string $audience,
        public string|null $nonce = null,
        public int $leeway = 60,
    ) {}
}
