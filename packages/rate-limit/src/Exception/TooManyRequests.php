<?php

declare(strict_types=1);

/**
 * A request was refused by its limit. An error handler answers it as 429 with Retry-After.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Exception;

final class TooManyRequests extends RateLimitException
{
    public const string CODE = 'too_many_requests';

    /**
     * @param int $retryAfter Seconds until the window ends
     */
    public function __construct(
        public readonly int $retryAfter,
    ) {
        parent::__construct('Too many requests; try again later.');
    }

    public function getStatusCode(): int
    {
        return 429;
    }

    public function getErrorCode(): string
    {
        return self::CODE;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return ['Retry-After' => (string) $this->retryAfter];
    }
}
