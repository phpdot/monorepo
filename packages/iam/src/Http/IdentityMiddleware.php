<?php

declare(strict_types=1);

/**
 * Puts the signed-in identity of this request on the identity context.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Iam\Authentication\Contract\AuthenticatorInterface;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Iam\Identities\Types\GuestIdentity;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class IdentityMiddleware implements MiddlewareInterface
{
    public function __construct(
        private AuthenticatorInterface $authenticator,
        private IdentityContext $context,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->context->setCurrent($this->authenticator->current() ?? new GuestIdentity());

        return $handler->handle($request);
    }
}
