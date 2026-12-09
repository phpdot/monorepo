<?php

declare(strict_types=1);

/**
 * Talks to providers through any PSR-18 client.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Transport;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\OAuth2\Client\Contract\TransportInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;

#[Singleton]
#[Binds(TransportInterface::class)]
final readonly class Psr18Transport implements TransportInterface
{
    private const int LARGEST = 262144;

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
    ) {}

    public function post(string $url, #[SensitiveParameter] array $fields): Answer|null
    {
        if (!str_starts_with($url, 'https://')) {
            return null;
        }

        $request = $this->requests->createRequest('POST', $url)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->streams->createStream(http_build_query($fields)));

        try {
            $response = $this->http->sendRequest($request);
        } catch (ClientExceptionInterface) {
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

        $decoded = strlen($body) > self::LARGEST ? null : json_decode($body, true, 16);

        if (!is_array($decoded)) {
            return null;
        }

        $named = [];

        foreach ($decoded as $name => $value) {
            $named[(string) $name] = $value;
        }

        return new Answer($response->getStatusCode(), $named);
    }
}
