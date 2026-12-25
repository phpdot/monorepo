<?php

declare(strict_types=1);

/**
 * The application's outbound PSR-18 client: symfony/http-client with the configured connect, idle and total
 * timeouts, answering with phpdot/http's messages.
 *
 * One object from outside, safe under Swoole coroutines: a curl handle may be driven by one coroutine at a time, so
 * each coroutine gets a client of its own, kept in its context for every call it makes. When it ends the client goes
 * to the next coroutine that asks, its connections still open: opening one to a service costs many times the call
 * itself. The client is held for the coroutine's whole life, not lent per call, because a response's body is read
 * from the live transfer after `sendRequest()` has returned; one with a body still being read is closed instead.
 * Outside a coroutine (CLI, tests) there is one client, as always.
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
use Psr\Http\Message\StreamInterface;
use SplStack;
use Swoole\Coroutine;
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Throwable;
use WeakMap;

#[Singleton]
#[Binds(ClientInterface::class)]
final readonly class HttpClient implements ClientInterface
{
    /** The key of this package's clients in a coroutine's context: each instance's own client, by the instance. */
    public const string CONTEXT_KEY = self::class;

    /** How many clients nobody uses are kept; after a burst the rest are closed. */
    private const int KEPT = 16;

    private Psr18Client $outside;

    /** @var SplStack<Psr18Client> Those whose coroutine ended, the last used first: its connections are the freshest */
    private SplStack $kept;

    /** @var WeakMap<Psr18Client, WeakMap<StreamInterface, true>> The bodies each client was asked for, while somebody holds them */
    private WeakMap $bodies;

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
        $this->kept = new SplStack();
        /** @var WeakMap<Psr18Client, WeakMap<StreamInterface, true>> $bodies */
        $bodies = new WeakMap();
        $this->bodies = $bodies;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $client = $this->client();
        $response = $client->sendRequest($request);

        if ($client !== $this->outside) {
            $bodies = $this->bodies[$client] ?? null;

            if (!$bodies instanceof WeakMap) {
                /** @var WeakMap<StreamInterface, true> $bodies */
                $bodies = new WeakMap();
                $this->bodies[$client] = $bodies;
            }

            $bodies[$response->getBody()] = true;
        }

        return $response;
    }

    /**
     * The client of the coroutine asking, for as long as it lives; outside a coroutine, the one client.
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
            $client = $this->kept->isEmpty() ? $this->make() : $this->kept->pop();
            $clients[$this] = $client;
            Coroutine::defer(function () use ($clients, $client): void {
                /** What the coroutine still asks for as it ends goes by another: this one may be somebody else's by then. */
                unset($clients[$this]);
                $this->giveBack($client);
            });
        }

        return $client;
    }

    /**
     * The coroutine ended: its client is the next one's, unless something it asked for is still being read.
     */
    private function giveBack(Psr18Client $client): void
    {
        $isFree = $this->kept->count() < self::KEPT && $this->isRead($client);

        unset($this->bodies[$client]);
        $client->reset(!$isFree);

        if ($isFree) {
            $this->kept->push($client);
        }
    }

    private function isRead(Psr18Client $client): bool
    {
        foreach ($this->bodies[$client] ?? [] as $body => $_) {
            try {
                if (!$body->eof()) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }

        return true;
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
