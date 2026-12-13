<?php

declare(strict_types=1);

/**
 * The application's outbound PSR-18 client: symfony/http-client with the configured connect, idle and total
 * timeouts, answering with phpdot/http's messages.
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
use Symfony\Component\HttpClient\HttpClient as SymfonyHttpClient;
use Symfony\Component\HttpClient\Psr18Client;

#[Singleton]
#[Binds(ClientInterface::class)]
final readonly class HttpClient implements ClientInterface
{
    private Psr18Client $client;

    /**
     * @param HttpClientConfig $config The timeouts
     * @param ResponseFactoryInterface $responses Makes the responses handed back
     * @param StreamFactoryInterface $streams Makes their bodies
     */
    public function __construct(HttpClientConfig $config, ResponseFactoryInterface $responses, StreamFactoryInterface $streams)
    {
        $this->client = new Psr18Client(
            SymfonyHttpClient::create([
                'max_connect_duration' => $config->connectTimeout,
                'timeout' => $config->idleTimeout,
                'max_duration' => $config->maxDuration,
            ]),
            $responses,
            $streams,
        );
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->client->sendRequest($request);
    }
}
