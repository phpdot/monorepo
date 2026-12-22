<?php

declare(strict_types=1);

/**
 * The application's outbound PSR-18 client: symfony/http-client with the configured connect, idle and total
 * timeouts, answering with phpdot/http's messages.
 *
 * One object from outside, safe under Swoole coroutines: a curl handle may be driven by one coroutine only, so each
 * coroutine gets its own client, kept in its context for every call it makes (connections stay reused inside it)
 * and closed when it ends. The client is held for the coroutine's whole life, not lent per call, because a
 * response's body is read from the live transfer after `sendRequest()` has returned. Outside a coroutine (CLI,
 * tests) there is one client, as always.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpClient;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Swoole\Coroutine;
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use WeakMap;

#[Singleton]
#[Binds(ClientInterface::class)]
final readonly class HttpClient implements ClientInterface
{
    /** The key of this package's clients in a coroutine's context: each instance's own client, by the instance. */
    public const string CONTEXT_KEY = self::class;

    private Psr18Client $outside;

    /**
     * @param HttpClientConfig $config The timeouts
     * @param ResponseFactoryInterface $responses Makes the responses handed back
     * @param StreamFactoryInterface $streams Makes their bodies
     */
    public function __construct(
        private HttpClientConfig $config,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {
        $this->outside = $this->make();
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->client()->sendRequest($request);
    }

    /**
     * The client of the coroutine asking, made the first time it asks and closed when it ends; outside a coroutine,
     * the one client.
     */
    private function client(): Psr18Client
    {
        if (!extension_loaded('swoole') || Coroutine::getCid() < 0) {
            return $this->outside;
        }

        $context = Coroutine::getContext();

        if ($context === null) {
            return $this->outside;
        }

        $clients = $context[self::CONTEXT_KEY] ?? null;

        if (!$clients instanceof WeakMap) {
            /** @var WeakMap<self, Psr18Client> $clients */
            $clients = new WeakMap();
            $context[self::CONTEXT_KEY] = $clients;
        }

        $client = $clients[$this] ?? null;

        if (!$client instanceof Psr18Client) {
            $client = $this->make();
            $clients[$this] = $client;
            Coroutine::defer(static fn() => $client->reset(true));
        }

        return $client;
    }

    private function make(): Psr18Client
    {
        return new Psr18Client(
            SymfonyHttpClient::create([
                'max_connect_duration' => $this->config->connectTimeout,
                'timeout' => $this->config->idleTimeout,
                'max_duration' => $this->config->maxDuration,
            ]),
            $this->responses,
            $this->streams,
        );
    }
}
