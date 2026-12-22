<?php

declare(strict_types=1);

/**
 * Trie Node
 *
 * Single node in the compiled segment trie.
 * Static children use hash lookup, dynamic children use regex matching.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Matcher;

use PHPdot\Routing\Route\Route;

final class TrieNode
{
    /**
     * @var array<string, TrieNode> Static segment children (hash lookup)
     */
    public array $staticChildren = [];

    /**
     * @var array<array{name: string, pattern: string|null, regex: string, seal: string|null, node: TrieNode}>
     */
    public array $dynamicChildren = [];

    /**
     * @var array{name: string, route_methods: array<string, list<Route>>}|null
     */
    public array|null $wildcard = null;

    /**
     * Method -> the routes terminating here, one per host: an exact host first, then a host pattern, then no host,
     * so a request is served by the most precise route its host matches.
     *
     * @var array<string, list<Route>>
     */
    public array $leaves = [];

    /**
     * @var array<string> All methods across leaves (for 405 detection)
     */
    public array $allowedMethods = [];
}
