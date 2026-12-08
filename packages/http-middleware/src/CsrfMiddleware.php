<?php

declare(strict_types=1);

/**
 * Refuses every request that is not a read unless it carries the CSRF token of its session.
 * Builds no response: it throws, and the error handler in front of it renders the refusal.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\HttpMiddleware\Exception\CsrfTokenMismatch;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class CsrfMiddleware implements MiddlewareInterface
{
    private const array READING = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * @param TracerInterface|null $tracer Logs each refusal when given
     * @param string $attribute Request attribute the session middleware puts the session under
     */
    public function __construct(
        private TracerInterface|null $tracer = null,
        private string $attribute = 'session',
    ) {}

    /**
     * @throws CsrfTokenMismatch When the request changes something and does not carry its session's token.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (in_array($request->getMethod(), self::READING, true)) {
            return $handler->handle($request);
        }

        $session = $request->getAttribute($this->attribute);
        $given = $this->given($request);

        if ($session instanceof SessionInterface && $given !== '' && hash_equals($session->token(), $given)) {
            return $handler->handle($request);
        }

        $this->tracer?->notice('access.csrf_refused', [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'fetch_site' => $request->getHeaderLine('Sec-Fetch-Site'),
            'had_session' => $session instanceof SessionInterface,
        ]);

        throw new CsrfTokenMismatch();
    }

    /**
     * The token the request carries: the header, else the body field. Empty when it carries none.
     */
    private function given(ServerRequestInterface $request): string
    {
        $header = $request->getHeaderLine('X-CSRF-Token');

        if ($header !== '') {
            return $header;
        }

        $body = $request->getParsedBody();
        $field = is_array($body) ? ($body['_token'] ?? null) : null;

        return is_string($field) ? $field : '';
    }
}
