<?php

declare(strict_types=1);

/**
 * Asks a breached-password range service over HTTP, through any PSR-18 client. Only the
 * five-character prefix travels, in the address; padding is asked for, so the size of an
 * answer says nothing. Whatever is not a plain answer means the service could not be asked.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Password\Breach;

use PHPdot\Password\Config\PasswordConfig;
use PHPdot\Password\Contract\RangeSourceInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

final readonly class HttpRangeSource implements RangeSourceInterface
{
    private const int LARGEST = 1_048_576;

    /**
     * @param ClientInterface $http The client decides how long to wait; give it a short timeout
     * @param RequestFactoryInterface $requests
     * @param PasswordConfig $config
     */
    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private PasswordConfig $config,
    ) {}

    public function range(string $prefix): string|null
    {
        if ($this->config->breachUrl === '' || preg_match('/^[0-9A-F]{5}$/D', $prefix) !== 1) {
            return null;
        }

        $request = $this->requests->createRequest('GET', rtrim($this->config->breachUrl, '/') . '/' . $prefix)->withHeader('Add-Padding', 'true');

        if ($this->config->breachUserAgent !== '') {
            $request = $request->withHeader('User-Agent', $this->config->breachUserAgent);
        }

        try {
            $response = $this->http->sendRequest($request);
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

        return strlen($body) > self::LARGEST ? null : $body;
    }
}
