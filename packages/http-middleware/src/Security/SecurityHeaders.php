<?php

declare(strict_types=1);

/**
 * Adds the security headers to every response. A header the response already carries is never overwritten.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Security;

use Closure;
use PHPdot\HttpMiddleware\Exception\InvalidCspSourceException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class SecurityHeaders implements MiddlewareInterface
{
    private Headers $headers;

    /**
     * @param (Closure(Headers): mixed)|null $configure Adjusts the headers; without it every default applies
     * @param ContainerInterface|null $container Resolves the request's CspNonce; needed only when the policy uses a nonce
     *
     * @throws InvalidCspSourceException When the policy uses a nonce and no container is given.
     */
    public function __construct(
        Closure|null $configure = null,
        private ContainerInterface|null $container = null,
    ) {
        $this->headers = new Headers();

        if ($configure !== null) {
            $configure($this->headers);
        }

        if ($this->headers->policy()?->usesNonce() === true && $container === null) {
            throw InvalidCspSourceException::nonceWithoutContainer();
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $policy = $this->headers->policy();
        $adding = $this->headers->fixed();

        if ($policy !== null) {
            $adding['Content-Security-Policy'] = $policy->render($this->host($request), $this->nonce($policy));
        }

        foreach ($adding as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }

        if ($this->headers->storesNothing() && !$response->hasHeader('Cache-Control') && $this->isPrivate($response)) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }

        return $response;
    }

    /**
     * A page, JSON or a redirect. A response that names no type is sent as a page, so it is treated as one.
     */
    private function isPrivate(ResponseInterface $response): bool
    {
        $type = strtolower($response->getHeaderLine('Content-Type'));
        $status = $response->getStatusCode();

        return $type === '' || str_contains($type, 'text/html') || str_contains($type, 'json') || ($status >= 300 && $status < 400);
    }

    private function nonce(Csp $policy): string|null
    {
        if (!$policy->usesNonce() || $this->container === null) {
            return null;
        }

        $nonce = $this->container->get(CspNonce::class);

        return $nonce instanceof CspNonce ? $nonce->value() : null;
    }

    /**
     * The host the request was made to, when it is nothing but a host and an optional port.
     */
    private function host(ServerRequestInterface $request): string
    {
        $authority = $request->getUri()->getAuthority();

        return preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$|^\[[0-9A-Fa-f:.]+\](:\d+)?$/D', $authority) === 1 ? $authority : '';
    }
}
