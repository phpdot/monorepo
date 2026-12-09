<?php

declare(strict_types=1);

/**
 * An issuer's published keys: fetched over https, kept for a while, and fetched again when a
 * token names a key nobody has seen. Between two attempts — successful or not, by this process
 * or another sharing the cache — the floor always passes, so neither a stream of made-up key
 * ids nor an issuer that is down turns into a stream of requests.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Jwt\KeySet;

use PHPdot\Jwt\Contract\KeySourceInterface;
use PHPdot\Jwt\Exception\InvalidKeyException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

final class RemoteKeySet implements KeySourceInterface
{
    private const int LARGEST = 262144;

    /**
     * @var array{keys: array<string, array<string, mixed>>, at: int}|null
     */
    private array|null $held = null;

    private int|null $asked = null;

    /**
     * @param ClientInterface $http
     * @param RequestFactoryInterface $requests
     * @param string $url The key set's https address
     * @param CacheInterface|null $cache Shares the keys between processes; this object's memory alone when null
     * @param int $keepSeconds How long fetched keys are used before asking again
     * @param int $floorSeconds The least time between two fetches, whatever asks
     *
     * @throws InvalidKeyException When the address is not https
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly string $url,
        private readonly CacheInterface|null $cache = null,
        private readonly int $keepSeconds = 3600,
        private readonly int $floorSeconds = 60,
    ) {
        if (preg_match('#^https://\S+$#D', $url) !== 1) {
            throw InvalidKeyException::insecureAddress();
        }
    }

    public function keys(bool $fresh = false): array
    {
        $now = time();
        $held = $this->held;

        if ($held === null || $this->due($held, $fresh, $now)) {
            $cached = $this->cached();
            $held = $cached !== null && ($held === null || $cached['at'] > $held['at']) ? $cached : $held;
            $this->held = $held;
        }

        if (($held !== null && !$this->due($held, $fresh, $now)) || !$this->mayAsk($now)) {
            return $held['keys'] ?? [];
        }

        $this->asked = $now;
        $this->remember($this->cacheKey() . '.asked', $now, max(1, $this->floorSeconds));
        $fetched = $this->fetch();

        if ($fetched === null) {
            return $held['keys'] ?? [];
        }

        $this->held = ['keys' => $fetched, 'at' => $now];
        $this->remember($this->cacheKey(), $this->held, max(1, $this->keepSeconds));

        return $fetched;
    }

    /**
     * @param array{keys: array<string, array<string, mixed>>, at: int} $held
     */
    private function due(array $held, bool $fresh, int $now): bool
    {
        return $now - $held['at'] >= ($fresh ? $this->floorSeconds : $this->keepSeconds);
    }

    /**
     * Whether the floor since the last attempt is over. An attempt counts whether it succeeded
     * or not, and whichever process made it.
     */
    private function mayAsk(int $now): bool
    {
        try {
            $shared = $this->cache?->get($this->cacheKey() . '.asked');
        } catch (Throwable) {
            $shared = null;
        }

        $last = max($this->asked ?? 0, is_int($shared) ? $shared : 0);

        return $now - $last >= $this->floorSeconds;
    }

    private function remember(string $key, mixed $value, int $seconds): void
    {
        try {
            $this->cache?->set($key, $value, $seconds);
        } catch (Throwable) {
            return;
        }
    }

    /**
     * @return array<string, array<string, mixed>>|null
     */
    private function fetch(): array|null
    {
        try {
            $response = $this->http->sendRequest($this->requests->createRequest('GET', $this->url)->withHeader('Accept', 'application/json'));
        } catch (ClientExceptionInterface) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $stream = $response->getBody();
        $body = '';

        while (!$stream->eof()) {
            $piece = $stream->read(8192);
            $body .= $piece;

            if ($piece === '' || strlen($body) > self::LARGEST) {
                break;
            }
        }

        if (strlen($body) > self::LARGEST) {
            return null;
        }

        $decoded = json_decode($body, true, 16);
        $keys = is_array($decoded) ? StaticKeySet::byId($decoded) : [];

        return $keys === [] ? null : $keys;
    }

    /**
     * @return array{keys: array<string, array<string, mixed>>, at: int}|null
     */
    private function cached(): array|null
    {
        try {
            $cached = $this->cache?->get($this->cacheKey());
        } catch (Throwable) {
            return null;
        }

        if (!is_array($cached) || !is_int($cached['at'] ?? null) || !is_array($cached['keys'] ?? null)) {
            return null;
        }

        return ['keys' => StaticKeySet::byId($cached['keys']), 'at' => $cached['at']];
    }

    private function cacheKey(): string
    {
        return 'phpdot.jwt.keys.' . hash('sha256', $this->url);
    }
}
