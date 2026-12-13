<?php

declare(strict_types=1);

/**
 * Lets only the guest through: the doors in front of sign-in. Someone already signed in is sent home with a 303.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Iam\Identities\IdentityContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class RequireGuest implements MiddlewareInterface
{
    public function __construct(
        private IdentityContext $context,
        private Refusal $refusal,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $this->context->authenticated()
            ? $this->refusal->signedIn()
            : $handler->handle($request);
    }
}
