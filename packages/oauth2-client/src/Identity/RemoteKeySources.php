<?php

declare(strict_types=1);

/**
 * Each provider's published keys, fetched once per address and kept for the life of the process.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Identity;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Jwt\Contract\KeySourceInterface;
use PHPdot\Jwt\KeySet\RemoteKeySet;
use PHPdot\OAuth2\Client\Contract\KeySourcesInterface;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\SimpleCache\CacheInterface;

#[Singleton]
#[Binds(KeySourcesInterface::class)]
final class RemoteKeySources implements KeySourcesInterface
{
    /**
     * @var array<string, KeySourceInterface>
     */
    private array $sets = [];

    /**
     * @param ClientInterface $http
     * @param RequestFactoryInterface $requests
     * @param ContainerInterface|null $container Asked for a PSR-16 cache, so the processes share the keys; each keeps its own without one
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly ContainerInterface|null $container,
    ) {}

    public function of(ProviderDefinition $provider): KeySourceInterface
    {
        return $this->sets[$provider->keys] ??= new RemoteKeySet($this->http, $this->requests, $provider->keys, $this->cache());
    }

    private function cache(): CacheInterface|null
    {
        $cache = $this->container?->has(CacheInterface::class) === true ? $this->container->get(CacheInterface::class) : null;

        return $cache instanceof CacheInterface ? $cache : null;
    }
}
