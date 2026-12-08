<?php

declare(strict_types=1);

/**
 * A locale resolver for tests that always finds the same thing, and counts how often it is asked.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Tests\Support;

use PHPdot\Contracts\I18n\LocaleResolverInterface;
use Psr\Http\Message\ServerRequestInterface;

final class FixedLocale implements LocaleResolverInterface
{
    public int $asked = 0;

    public function __construct(
        private readonly string|null $found,
    ) {}

    public function resolve(ServerRequestInterface $request): string|null
    {
        $this->asked++;

        return $this->found;
    }
}
