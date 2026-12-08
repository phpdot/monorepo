<?php

declare(strict_types=1);

/**
 * Parses an application/json request body into the PSR-7 parsed body, so handlers read
 * getParsedBody() instead of decoding by hand. A body that is not JSON is refused here, not
 * by a misleading validation error downstream. Builds no response: it throws, and the error
 * handler in front of it renders the refusal. Other content types, empty bodies and
 * top-level scalars pass through untouched.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use PHPdot\HttpMiddleware\Exception\MalformedJsonBody;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class JsonBodyMiddleware implements MiddlewareInterface
{
    /**
     * @throws MalformedJsonBody When the body is declared as JSON and cannot be decoded.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!str_contains(strtolower($request->getHeaderLine('Content-Type')), 'application/json')) {
            return $handler->handle($request);
        }

        $raw = (string) $request->getBody();

        if (trim($raw) === '') {
            return $handler->handle($request);
        }

        $decoded = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new MalformedJsonBody();
        }

        if (is_array($decoded)) {
            $request = $request->withParsedBody($decoded);
        }

        return $handler->handle($request);
    }
}
