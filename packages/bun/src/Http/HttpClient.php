<?php

declare(strict_types=1);

/**
 * bun's own PSR-18 client + PSR-17 request factory for registry access and binary download.
 *
 * Wraps symfony/http-client (redirect-following, TLS, streaming) behind the PSR interfaces. It is
 * bun's alone: {@see \PHPdot\Bun\Registry\NpmRegistryClient} and {@see \PHPdot\Bun\Runtime\BinaryDownloader}
 * ask for it by #[Inject], with limits sized for a large download; the application's own client
 * (phpdot/http-client) is never replaced by a build tool's.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Bun\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPdot\Container\Attribute\Singleton;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

#[Singleton]
final class HttpClient implements ClientInterface, RequestFactoryInterface
{
    /**
     * Seconds to open a connection to the registry, TLS included.
     */
    private const float CONNECT_TIMEOUT = 10.0;

    /**
     * Idle (inactivity) timeout in seconds — a stalled transfer fails instead of hanging forever.
     */
    private const float IDLE_TIMEOUT = 30.0;

    /**
     * Seconds a whole transfer may take: the runtime binary is tens of megabytes on a slow line.
     */
    private const float MAX_DURATION = 900.0;

    private readonly Psr18Client $client;

    /**
     * Build a PSR-18 client backed by Symfony HttpClient and nyholm PSR-17 factories.
     */
    public function __construct()
    {
        $factory = new Psr17Factory();
        $this->client = new Psr18Client(
            SymfonyHttpClient::create(['max_connect_duration' => self::CONNECT_TIMEOUT, 'timeout' => self::IDLE_TIMEOUT, 'max_duration' => self::MAX_DURATION]),
            $factory,
            $factory,
        );
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->client->sendRequest($request);
    }

    /**
     * @param string|UriInterface $uri
     */
    public function createRequest(string $method, $uri): RequestInterface
    {
        return $this->client->createRequest($method, $uri);
    }
}
