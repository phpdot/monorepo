<?php

declare(strict_types=1);

/**
 * Answers a caller that asked for JSON with {"redirect": "<address>"} in place of a redirect.
 * A script's fetch follows a redirect silently and is handed the page behind it, so the script
 * would read HTML where it expected JSON; told the address, it can go there itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class JsonRedirects implements MiddlewareInterface
{
    public function __construct(
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    /**
     * Whether the request's Accept header names JSON. A script that asks for a page does not count.
     */
    public static function wantsJson(ServerRequestInterface $request): bool
    {
        return str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json');
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $status = $response->getStatusCode();
        $location = $response->getHeaderLine('Location');

        if ($status < 300 || $status >= 400 || $location === '') {
            return $response;
        }

        if (!self::wantsJson($request)) {
            return $response->withAddedHeader('Vary', 'Accept');
        }

        $answer = $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Vary', 'Accept')
            ->withBody($this->streams->createStream(json_encode(
                ['redirect' => $location],
                JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE,
            )));

        foreach ($response->getHeader('Set-Cookie') as $cookie) {
            $answer = $answer->withAddedHeader('Set-Cookie', $cookie);
        }

        return $answer;
    }
}
