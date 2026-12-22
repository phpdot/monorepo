<?php

declare(strict_types=1);

/**
 * A route's host with parameters, such as `{workspace}.example.com:8443`.
 *
 * Each label is either written as it is or one whole parameter, with the same syntax and type conditions as a path
 * parameter. A parameter matches one label only, never a dot, and in lower case; the port, when written, must be
 * the request's own. The package fixes no name: whatever is between the braces comes back under that name.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Matcher;

use PHPdot\Routing\Compiler\PatternRegistry;
use PHPdot\Routing\Exception\RoutingException;

final readonly class HostPattern
{
    /**
     * @param string $host The host as the route wrote it
     * @param list<string> $labels Each label, lower case; a parameter's label is its name
     * @param array<int, array{name: string, type: string, regex: string}> $parameters The parameters, by label position
     * @param string $port The port written after the host, or ''
     */
    private function __construct(
        public string $host,
        private array $labels,
        private array $parameters,
        private string $port,
    ) {}

    /**
     * Whether a route host holds a parameter.
     *
     * @param string $host The host as the route wrote it
     *
     * @return bool
     */
    public static function isPattern(string $host): bool
    {
        return str_contains($host, '{');
    }

    /**
     * Read a route host, refusing what a host parameter cannot be.
     *
     * @param string $host The host as the route wrote it
     * @param PatternRegistry $patterns The named types
     * @param array<string, string> $where The route's type conditions
     *
     * @throws RoutingException When a label mixes a parameter with text, or a parameter is sealed, optional or a wildcard
     *
     * @return self
     */
    public static function of(string $host, PatternRegistry $patterns, array $where = []): self
    {
        $port = '';

        if (preg_match('/^(.*):(\d{1,5})$/D', $host, $found) === 1) {
            [, $name, $port] = $found;
        } else {
            $name = $host;
        }

        $labels = [];
        $parameters = [];

        foreach (explode('.', $name) as $position => $label) {
            if (!str_contains($label, '{') && !str_contains($label, '}')) {
                $labels[] = strtolower($label);
                continue;
            }

            if (preg_match('/^\{[a-zA-Z_]\w*(?::[a-zA-Z_][a-zA-Z0-9_]*)?\}$/D', $label) !== 1) {
                throw new RoutingException("Host '{$host}': a label is either written as it is or one whole parameter, such as {workspace}; sealed, optional and wildcard parameters cannot be a host's.");
            }

            $parsed = $patterns->parseSegment($label, $where) ?? throw new RoutingException("Host '{$host}' has a parameter that cannot be read: '{$label}'.");

            if (in_array($parsed['name'], array_column($parameters, 'name'), true)) {
                throw new RoutingException("Host '{$host}' names '{$parsed['name']}' twice: a parameter has one place.");
            }
            $labels[] = $parsed['name'];
            $parameters[$position] = ['name' => $parsed['name'], 'type' => $parsed['type'], 'regex' => $parsed['regex']];
        }

        return new self($host, $labels, $parameters, $port);
    }

    /**
     * The names of the parameters, in the order they are written.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_column($this->parameters, 'name');
    }

    /**
     * The type of each parameter, by name.
     *
     * @return array<string, string>
     */
    public function types(): array
    {
        return array_column($this->parameters, 'type', 'name');
    }

    /**
     * The parameters' values when the request's host is this one, or null.
     *
     * @param string $host The request's Host header
     *
     * @return array<string, string>|null
     */
    public function match(string $host): array|null
    {
        $host = strtolower($host);
        $port = '';

        if (preg_match('/^(.*):(\d{1,5})$/D', $host, $found) === 1) {
            [, $host, $port] = $found;
        }

        $labels = explode('.', $host);

        if ($port !== $this->port || count($labels) !== count($this->labels)) {
            return null;
        }

        $values = [];

        foreach ($labels as $position => $label) {
            $parameter = $this->parameters[$position] ?? null;

            if ($parameter === null) {
                if ($label !== $this->labels[$position]) {
                    return null;
                }

                continue;
            }

            if (!self::fits($parameter['regex'], $label)) {
                return null;
            }

            $values[$parameter['name']] = $label;
        }

        return $values;
    }

    /**
     * The host with each parameter filled from the values given.
     *
     * @param array<string, string|int> $values The values, by name
     * @param string $route The route's name, for the error
     *
     * @throws RoutingException When a parameter has no value, or its value is not one label of its type
     *
     * @return string
     */
    public function fill(array $values, string $route): string
    {
        $labels = $this->labels;

        foreach ($this->parameters as $position => $parameter) {
            $value = $values[$parameter['name']] ?? throw new RoutingException("Route '{$route}' needs the host parameter '{$parameter['name']}' and none was given or matched.");
            $value = (string) $value;

            if ($value !== strtolower($value) || !self::fits($parameter['regex'], $value)) {
                throw new RoutingException("Host parameter '{$parameter['name']}' of route '{$route}' is one lower-case label of its type: the value given is not.");
            }

            $labels[$position] = $value;
        }

        return implode('.', $labels) . ($this->port === '' ? '' : ':' . $this->port);
    }

    /**
     * Whether a label is one DNS label (letters, digits, inner hyphens, at most 63) and a value of the parameter's
     * type, so a value can never carry a dot, a slash or anything else that would move a link to another host.
     *
     * @param string $regex The parameter's type
     * @param string $label The label
     *
     * @return bool
     */
    private static function fits(string $regex, string $label): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label) === 1 && preg_match('/^(?:' . $regex . ')$/D', $label) === 1;
    }
}
