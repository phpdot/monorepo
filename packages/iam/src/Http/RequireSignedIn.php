<?php

declare(strict_types=1);

/**
 * Lets only signed-in people through. A browser asking for a page is sent to the sign-in page with the address to come back to; anything else is refused with 401.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Iam\Exception\NotSignedIn;
use PHPdot\Iam\Identities\IdentityContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class RequireSignedIn implements MiddlewareInterface
{
    public function __construct(
        private IdentityContext $context,
        private Refusal $refusal,
    ) {}

    /**
     * @throws NotSignedIn When nobody is signed in
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->context->authenticated()) {
            $this->refusal->unauthenticated($request);
        }

        return $handler->handle($request);
    }
}
