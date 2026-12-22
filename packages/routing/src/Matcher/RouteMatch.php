<?php

declare(strict_types=1);

/**
 * Route Match
 *
 * Immutable result of a successful route match.
 * Contains the matched route and extracted parameters.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Matcher;

use PHPdot\Routing\Route\Route;

final class RouteMatch
{
    /**
     * A successful match: the route and the parameters extracted from the URI.
     *
     * @param Route $route Matched route definition
     * @param array<string, mixed> $parameters Extracted route parameters, the path's and the host's
     * @param list<string> $hostParameters The names of those the host gave
     */
    public function __construct(
        private readonly Route $route,
        private readonly array $parameters = [],
        private readonly array $hostParameters = [],
    ) {}

    /**
     * Get the matched route.
     *
     * @return Route Matched route definition
     */
    public function getRoute(): Route
    {
        return $this->route;
    }

    /**
     * Get all extracted route parameters.
     *
     * @return array<string, mixed> Parameter name-value pairs
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    /**
     * Get a single parameter by key with optional default.
     *
     * @param string $key Parameter name
     * @param mixed $default Fallback value if parameter is absent
     *
     * @return mixed Parameter value or default
     */
    public function getParameter(string $key, mixed $default = null): mixed
    {
        return $this->parameters[$key] ?? $default;
    }

    /**
     * Check if a parameter exists.
     *
     * @param string $key Parameter name
     *
     * @return bool True if the parameter is set
     */
    public function hasParameter(string $key): bool
    {
        return isset($this->parameters[$key]);
    }

    /**
     * The parameters the path gave, in order: what a handler receives after the request. The host's are request
     * attributes and route parameters like the path's, but never handler arguments, so a group moved onto a
     * host pattern keeps every handler's signature.
     *
     * @return array<string, mixed>
     */
    public function getPathParameters(): array
    {
        return array_diff_key($this->parameters, array_flip($this->hostParameters));
    }

    /**
     * The names of the parameters the host gave.
     *
     * @return list<string>
     */
    public function getHostParameters(): array
    {
        return $this->hostParameters;
    }
}
