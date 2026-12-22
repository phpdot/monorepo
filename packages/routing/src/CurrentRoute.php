<?php

declare(strict_types=1);

/**
 * The route the request is on. Filled by the router when a route matches; empty when nothing
 * matched, so an error page can still ask and be told no.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Routing\CurrentRouteNameInterface;
use Psr\Http\Message\UriInterface;

#[Scoped(inherit: true)]
#[Binds(CurrentRouteNameInterface::class)]
final class CurrentRoute implements CurrentRouteNameInterface
{
    private MatchedRoute|null $route = null;

    private string $url = '';

    /**
     * @param UriInterface $uri The address of this page as the router links it: its host is configured, never the request's
     */
    public function set(MatchedRoute $route, UriInterface $uri): void
    {
        $this->route = $route;
        $this->url = (string) $uri;
    }

    /**
     * The matched route's name; null when nothing matched or the route has no name.
     */
    public function name(): string|null
    {
        return $this->route?->getName();
    }

    /**
     * @return array<string, mixed> The matched route's parameters; empty when nothing matched
     */
    public function params(): array
    {
        return $this->route === null ? [] : $this->route->parameters;
    }

    /**
     * The values the matched route's host gave its parameters, which a link to a route on the same host pattern
     * takes when it is given none.
     *
     * @return array<string, string|int>
     */
    public function hostParams(): array
    {
        if ($this->route === null) {
            return [];
        }

        return array_filter($this->route->hostParameters(), static fn(mixed $value): bool => is_string($value) || is_int($value));
    }

    /**
     * The address of this page, query included: what a link back to it needs. Empty when nothing matched.
     */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * Whether the current route is, or lives under, any of the given names: 'mail' matches
     * 'mail', 'mail:inbox' and 'mail.open'. Always false when nothing matched.
     *
     * @param string|list<string> $patterns One route name, or several
     */
    public function is(string|array $patterns): bool
    {
        $current = $this->name();

        if ($current === null || $current === '') {
            return false;
        }

        foreach (is_array($patterns) ? $patterns : [$patterns] as $pattern) {
            if (self::matches($current, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the pattern is the name, or a prefix of it by whole segments split on ':' and '.'.
     */
    private static function matches(string $current, string $pattern): bool
    {
        if ($current === $pattern) {
            return true;
        }

        if (!str_contains($current, ':') && !str_contains($current, '.')) {
            return false;
        }

        if (str_ends_with($pattern, ':') || str_ends_with($pattern, '.')) {
            return false;
        }

        $currentParts = self::segments($current);
        $patternParts = self::segments($pattern);
        $count = count($patternParts);

        if ($count === 0 || $count > count($currentParts)) {
            return false;
        }

        return array_slice($currentParts, 0, $count) === $patternParts;
    }

    /**
     * @return list<string>
     */
    private static function segments(string $name): array
    {
        $parts = preg_split('/[:.]/', $name);

        return array_values(array_filter(
            $parts === false ? [] : $parts,
            static fn(string $part): bool => $part !== '',
        ));
    }
}
