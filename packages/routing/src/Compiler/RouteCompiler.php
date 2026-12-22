<?php

declare(strict_types=1);

/**
 * Route Compiler
 *
 * Compiles a flat RouteCollection into a TrieNode tree for fast matching.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Compiler;

use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Matcher\HostPattern;
use PHPdot\Routing\Matcher\TrieNode;
use PHPdot\Routing\Route\Route;
use PHPdot\Routing\Route\RouteCollection;

final class RouteCompiler
{
    /**
     * @var array<int, array<string, HostPattern>>
     */
    private array $hosts = [];

    /**
     * Compiles route patterns into matchable segment sequences.
     *
     * @param PatternRegistry $patterns Segment pattern parser
     */
    public function __construct(
        private readonly PatternRegistry $patterns,
    ) {}

    /**
     * The host patterns of the routes compiled last, by route object id and host.
     *
     * @return array<int, array<string, HostPattern>>
     */
    public function hosts(): array
    {
        return $this->hosts;
    }

    /**
     * Compile a flat route collection into a trie tree.
     *
     * @param RouteCollection $routes Route collection to compile
     *
     * @return TrieNode Root node of the compiled trie
     */
    public function compile(RouteCollection $routes): TrieNode
    {
        $root = new TrieNode();
        $this->hosts = [];

        foreach ($routes->all() as $route) {
            $this->insertRoute($root, $route);
        }

        return $root;
    }

    /**
     * Insert a single route into the trie, expanding optional segments.
     *
     * @param TrieNode $root Root node of the trie
     * @param Route $route Route to insert
     *
     * @return void
     */
    private function insertRoute(TrieNode $root, Route $route): void
    {
        $segments = $route->getSegments();
        $where = $route->getWhere();
        $sealed = [];
        $named = [];

        foreach ($segments as $segment) {
            $parsed = $this->patterns->parseSegment($segment, $where);

            if ($parsed !== null && $parsed['sealed']) {
                $sealed[] = $parsed['name'];
            }

            if ($parsed !== null) {
                $named[] = $parsed['name'];
            }
        }

        $hosts = $route->getHosts();
        $patterned = array_filter($hosts, HostPattern::isPattern(...));

        if ($patterned !== [] && count($hosts) > 1) {
            throw new RoutingException("Route '{$route->getPattern()}' has a host pattern and other hosts: a route on a host pattern has that one host, so its links and its values come from the host it matched.");
        }

        foreach ($patterned as $host) {

            $pattern = HostPattern::of($host, $this->patterns, $where);
            $clash = array_intersect($pattern->names(), $named);

            if ($clash !== []) {
                throw new RoutingException("Route '{$route->getPattern()}' names '" . implode("', '", $clash) . "' in its host and in its path: a parameter has one place.");
            }

            $this->hosts[spl_object_id($route)][$host] = $pattern;
        }

        foreach ($route->sealedByName() as $named) {
            if ($named === '*' ? $sealed === [] : !in_array($named, $sealed, true)) {
                throw new RoutingException("Route '{$route->getPattern()}' names a purpose with ->seals() for a parameter it does not seal: mark it, such as {id:uuid|sealed}.");
            }
        }

        foreach (count($sealed) > 1 ? $sealed : [] as $name) {
            if ($route->sealsAllAlike($name)) {
                throw new RoutingException("Route '{$route->getPattern()}' seals " . count($sealed) . " parameters: name the purpose of each, ->seals(['id' => 'app.thing', ...]).");
            }
        }

        $optionalIndex = $this->findOptionalIndex($segments, $where);

        if ($optionalIndex !== null) {
            $withoutSegments = array_values(
                array_filter($segments, static fn(int $i): bool => $i !== $optionalIndex, ARRAY_FILTER_USE_KEY),
            );
            $this->insertSegments($root, $withoutSegments, $route, $where);

            $withSegments = $segments;
            $withSegments[$optionalIndex] = preg_replace('/\?\}$/', '}', $segments[$optionalIndex]) ?? $segments[$optionalIndex];
            $this->insertSegments($root, $withSegments, $route, $where);
        } else {
            $this->insertSegments($root, $segments, $route, $where);
        }
    }

    /**
     * Insert parsed segments into the trie for a given route.
     *
     * @param TrieNode $root Root node of the trie
     * @param array<string> $segments Parsed URL segments
     * @param Route $route Route being inserted
     * @param array<string, string> $where Parameter constraint overrides
     *
     * @throws RoutingException If a duplicate route is detected
     *
     * @return void
     */
    private function insertSegments(TrieNode $root, array $segments, Route $route, array $where): void
    {
        $node = $root;

        foreach ($segments as $segment) {
            $parsed = $this->patterns->parseSegment($segment, $where);

            if ($parsed === null) {
                if (!isset($node->staticChildren[$segment])) {
                    $node->staticChildren[$segment] = new TrieNode();
                }
                $node = $node->staticChildren[$segment];
                continue;
            }

            if ($parsed['wildcard']) {
                if ($node->wildcard === null) {
                    $node->wildcard = [
                        'name' => $parsed['name'],
                        'route_methods' => [],
                    ];
                } elseif ($node->wildcard['name'] !== $parsed['name']) {
                    throw new RoutingException("Route '{$route->getPattern()}' names its wildcard '{$parsed['name']}' where another route on this path names it '{$node->wildcard['name']}': one slot has one name.");
                }
                foreach ($route->getMethods() as $method) {
                    $node->wildcard['route_methods'][$method] = self::placed($node->wildcard['route_methods'][$method] ?? [], $route, $method);
                }

                return;
            }

            $seal = $parsed['sealed'] ? $route->sealPurpose($parsed['name']) : null;

            if ($parsed['sealed'] && $seal === null) {
                throw new RoutingException("Route '{$route->getPattern()}' seals '{$parsed['name']}' but names no purpose: add ->seals('app.thing').");
            }

            $found = false;
            foreach ($node->dynamicChildren as &$child) {
                if ($child['name'] === $parsed['name'] && $child['regex'] === $parsed['regex'] && $child['seal'] === $seal) {
                    $node = $child['node'];
                    $found = true;
                    break;
                }
            }
            unset($child);

            if (!$found) {
                $newNode = new TrieNode();
                $node->dynamicChildren[] = [
                    'name' => $parsed['name'],
                    'pattern' => $parsed['type'] !== '' ? $parsed['type'] : null,
                    'regex' => $parsed['regex'],
                    'seal' => $seal,
                    'node' => $newNode,
                ];
                $node = $newNode;
            }
        }

        foreach ($route->getMethods() as $method) {
            $node->leaves[$method] = self::placed($node->leaves[$method] ?? [], $route, $method);
        }
        $node->allowedMethods = array_keys($node->leaves);
    }

    /**
     * A host as the matcher sees it: lower case, its parameters' names dropped and their types kept, so two patterns
     * that differ only by a name are the same host.
     *
     * @param string $host
     *
     * @return string
     */
    private static function hostShape(string $host): string
    {
        return (string) preg_replace('/\{[^}:]+(:[^}]*)?\}/', '{$1}', strtolower($host));
    }

    /**
     * The routes of one path and method with another one placed among them: an exact host first, then a host
     * pattern, then no host, so the most precise route a request's host matches serves it. One path is served once
     * per host: a route sharing a host with another, or two with no host, is a duplicate.
     *
     * @param list<Route> $routes The routes already there
     * @param Route $route The route to place
     * @param string $method The method they share
     *
     * @throws RoutingException When the route shares a host with one already there
     *
     * @return list<Route>
     */
    private static function placed(array $routes, Route $route, string $method): array
    {
        $hosts = array_map(self::hostShape(...), $route->getHosts());

        foreach ($routes as $existing) {
            $theirs = array_map(self::hostShape(...), $existing->getHosts());

            if (($hosts === [] && $theirs === []) || array_intersect($hosts, $theirs) !== []) {
                throw new RoutingException("Duplicate route: {$method} /{$route->getPattern()} conflicts with {$method} /{$existing->getPattern()}" . ($hosts === [] ? '' : ' on ' . implode(', ', array_intersect($hosts, $theirs))));
            }
        }

        $routes[] = $route;
        usort($routes, static fn(Route $a, Route $b): int => self::precision($a) <=> self::precision($b));

        return $routes;
    }

    /**
     * 0 for a route on exact hosts only, 1 for one on a host pattern, 2 for one on any host.
     */
    private static function precision(Route $route): int
    {
        $hosts = $route->getHosts();

        return match (true) {
            $hosts === [] => 2,
            array_filter($hosts, HostPattern::isPattern(...)) !== [] => 1,
            default => 0,
        };
    }

    /**
     * Find the index of the first optional segment.
     *
     * @param array<string> $segments Parsed URL segments
     * @param array<string, string> $where Parameter constraint overrides
     *
     * @return int|null Index of the first optional segment, or null if none
     */
    private function findOptionalIndex(array $segments, array $where): int|null
    {
        foreach ($segments as $i => $segment) {
            $parsed = $this->patterns->parseSegment($segment, $where);
            if ($parsed !== null && $parsed['optional']) {
                return $i;
            }
        }

        return null;
    }
}
