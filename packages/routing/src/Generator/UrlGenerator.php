<?php

declare(strict_types=1);

/**
 * URL Generator
 *
 * Generates URLs from named routes with parameter substitution. A link is a full
 * URL whenever the host is known: the route's own host, else the default base URL.
 * The host is configuration; it never comes from a request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Generator;

use Closure;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Routing\Compiler\PatternRegistry;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Matcher\HostPattern;
use PHPdot\Routing\Route\Route;
use PHPdot\Routing\Route\RouteCollection;
use PHPdot\Routing\Utils\Path;

final class UrlGenerator
{
    /**
     * Generates URLs for named routes from the registered collection.
     *
     * The base path is part of generation, not just of matching: the router
     * strips it from incoming requests, so a URL generated without it points
     * outside the deployment and 404s. An app served from /app must be linked
     * to as /app/…, and this is the only place that can know it.
     *
     * @param RouteCollection $routes Collection of registered routes
     * @param string $basePath Deployment prefix, '' or '/prefix' (no trailing slash)
     * @param string $baseUrl Origin of routes that name no host, such as 'https://example.com'; '' when unknown
     * @param PatternRegistry $patterns The parameter types the routes were registered with
     * @param CipherInterface|null $cipher Seals the ids of sealed parameters
     * @param array<string, string|int> $matchedHost The host values the current request matched, the default of a
     *                                               host parameter a link is given no value for
     */
    public function __construct(
        private readonly RouteCollection $routes,
        private readonly string $basePath = '',
        private readonly string $baseUrl = '',
        private readonly PatternRegistry $patterns = new PatternRegistry(),
        private readonly CipherInterface|null $cipher = null,
        private readonly array $matchedHost = [],
    ) {}

    /**
     * Generate the URL of a named route: absolute when its host is known, a path otherwise.
     *
     * @param string $name Route name
     * @param array<string, string|int> $parameters Route parameter values
     * @param array<string, string|int> $query Query string parameters
     *
     * @throws RoutingException If route name not found or required parameter missing
     *
     * @return string Generated URL with optional query string
     */
    public function generate(string $name, array $parameters = [], array $query = []): string
    {
        $route = $this->named($name);
        $url = $this->origin($route, $parameters + $this->matchedHost) . $this->pathOf($route, $name, $parameters);

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    /**
     * Generate a URL path without host or query string.
     *
     * @param string $name Route name
     * @param array<string, string|int> $parameters Route parameter values
     *
     * @throws RoutingException If route name not found or required parameter missing
     *
     * @return string Generated URL path
     */
    public function path(string $name, array $parameters = []): string
    {
        return $this->pathOf($this->named($name), $name, $parameters);
    }

    /**
     * Whether a string is a bare host with an optional port, as a Host header carries it.
     */
    public static function isHost(string $host): bool
    {
        return preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/D', $host) === 1;
    }

    /**
     * @throws RoutingException If no route has the name
     */
    private function named(string $name): Route
    {
        return $this->routes->findByName($name) ?? throw new RoutingException("Route '{$name}' not found.");
    }

    /**
     * The origin a route is linked on: its first host over https, else the default base URL;
     * '' when neither is known. A host with parameters is filled from the values given.
     *
     * @param Route $route The route
     * @param array<string, mixed> $values The values of its host parameters, by name
     *
     * @throws RoutingException If the route's host is not a bare host, or a host parameter has no fitting value
     */
    public function origin(Route $route, array $values = []): string
    {
        $host = $route->getHosts()[0] ?? null;

        if ($host === null) {
            return $this->baseUrl;
        }

        if (HostPattern::isPattern($host)) {
            $given = array_filter($values, static fn(mixed $value): bool => is_string($value) || is_int($value));
            $host = HostPattern::of($host, $this->patterns, $route->getWhere())->fill($given, $route->getName() ?? $route->getPattern());
        }

        if (!self::isHost($host)) {
            throw new RoutingException("'{$host}' cannot be linked to: a route host is a host name with an optional port.");
        }

        return 'https://' . $host;
    }

    /**
     * The origin a route is linked on with its host parameters left as placeholders, as the browser's route
     * catalog carries it: the page fills them, never the server for one request.
     *
     * @param Route $route The route
     *
     * @throws RoutingException If the route's host is not a bare host
     */
    public function pattern(Route $route): string
    {
        $host = $route->getHosts()[0] ?? null;

        if ($host === null || !HostPattern::isPattern($host)) {
            return $this->origin($route);
        }

        HostPattern::of($host, $this->patterns, $route->getWhere());

        return 'https://' . $host;
    }

    /**
     * @param array<string, string|int> $parameters Route parameter values
     *
     * @throws RoutingException If a required parameter is missing
     */
    private function pathOf(Route $route, string $name, array $parameters): string
    {
        $segments = $route->getSegments();
        $path = [];

        foreach ($segments as $segment) {
            if (!str_starts_with($segment, '{')) {
                $path[] = $segment;
                continue;
            }

            $parsed = $this->patterns->parseSegment($segment, $route->getWhere()) ?? throw new RoutingException("Route '{$name}' has a parameter that cannot be read: '{$segment}'.");
            $paramName = $parsed['name'];

            if (isset($parameters[$paramName])) {
                $path[] = $this->encodeSegment($this->sealed($route, $name, $parsed, (string) $parameters[$paramName]), $parsed['wildcard']);
                continue;
            }

            $default = $route->getDefaults()[$paramName] ?? null;

            if ($default !== null) {
                $path[] = $this->encodeSegment($this->sealed($route, $name, $parsed, (string) ($default instanceof Closure ? $default($parameters) : $default)), $parsed['wildcard']);

                continue;
            }

            if ($parsed['optional']) {
                break;
            }

            if ($parsed['wildcard']) {
                throw new RoutingException("Wildcard parameter '{$paramName}' is required for route '{$name}'.");
            }

            throw new RoutingException("Missing required parameter '{$paramName}' for route '{$name}'.");
        }

        return Path::deployed($this->basePath, $path);
    }

    /**
     * Check if a named route exists.
     *
     * @param string $name Route name to check
     *
     * @return bool True if the route exists
     */
    public function has(string $name): bool
    {
        return $this->routes->findByName($name) !== null;
    }

    /**
     * The value as it goes into the path: sealed for the route's purpose when the parameter is sealed.
     *
     * @param array{name: string, type: string, regex: string, optional: bool, wildcard: bool, sealed: bool} $parsed
     *
     * @throws RoutingException When the value is not of the declared type, the route names no purpose, or no cipher is bound
     */
    private function sealed(Route $route, string $name, array $parsed, string $value): string
    {
        if (!$parsed['sealed']) {
            return $value;
        }

        if (preg_match('/^' . $parsed['regex'] . '$/D', $value) !== 1) {
            throw new RoutingException("Parameter '{$parsed['name']}' of route '{$name}' is sealed as {$parsed['type']}: the value given is not one.");
        }

        $purpose = $route->sealPurpose($parsed['name']) ?? throw new RoutingException("Route '{$name}' seals '{$parsed['name']}' but names no purpose: add ->seals('app.thing').");

        if ($this->cipher === null) {
            throw new RoutingException("Parameter '{$parsed['name']}' of route '{$name}' is sealed and nothing can seal it: bind " . CipherInterface::class . '.');
        }

        return $this->cipher->encrypt($value, $purpose);
    }

    /**
     * Percent-encode a parameter value for a URL path segment.
     *
     * Wildcard values are multi-segment catch-all paths: each segment is
     * encoded, but the separating slashes are preserved so the path structure
     * survives. A slash in an ordinary single-segment parameter is encoded
     * (it would otherwise escape its segment and corrupt the path).
     *
     * @param string $value
     * @param bool $wildcard
     *
     * @return string
     */
    private function encodeSegment(string $value, bool $wildcard): string
    {
        if (!$wildcard) {
            return rawurlencode($value);
        }

        return implode('/', array_map('rawurlencode', explode('/', $value)));
    }
}
