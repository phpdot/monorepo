<?php

declare(strict_types=1);

/**
 * The router middleware every guard answers through, and the guard of a route that states none.
 *
 * A route is guarded by a permission, by a signed-in reader, or is public by saying so. A route
 * that states nothing asks for someone real: a signed-in person or an API client, never the guest.
 * So a forgotten guard is "anyone signed in", never "everyone".
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Iam\Authorization\Contract\AuthorizerInterface;
use PHPdot\Iam\Exception\AuthorizationDeniedException;
use PHPdot\Iam\Exception\NoIdentityException;
use PHPdot\Iam\Exception\NotSignedIn;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Routing\MatchedRoute;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class RouteGuards implements MiddlewareInterface
{
    public function __construct(
        private IdentityContext $context,
        private AuthorizerInterface $authorizer,
        private Refusal $refusal,
    ) {}

    /**
     * @throws NoIdentityException When no entry point set an identity
     * @throws NotSignedIn When a guest asks an unguarded route for anything but a page
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $armed = $request->withAttribute(self::class, $this);

        if ($this->guarded($request)) {
            return $handler->handle($armed);
        }

        return $this->refused($request, []) ?? $handler->handle($armed);
    }

    /**
     * The answer to a request that may not go on, or null when it may.
     *
     * @param list<string> $required The permissions asked for, all of them; none asks only for someone real
     *
     * @throws NoIdentityException When no entry point set an identity
     * @throws NotSignedIn When a guest asks for anything but a page
     * @throws AuthorizationDeniedException When someone signed in lacks a permission asked for
     */
    public function refused(ServerRequestInterface $request, array $required): ResponseInterface|null
    {
        if (!$this->context->authenticated()) {
            return $this->refusal->unauthenticated($request);
        }

        if ($required !== [] && !$this->authorizer->hasAll($required)) {
            $this->refusal->denied($request, $required);
        }

        return null;
    }

    private function guarded(ServerRequestInterface $request): bool
    {
        foreach (MatchedRoute::from($request)?->route->getMiddlewares() ?? [] as $middleware) {
            if ($middleware === RequireSignedIn::class || $middleware === RequireGuest::class || PermissionMiddleware::made($middleware)) {
                return true;
            }
        }

        return false;
    }
}
