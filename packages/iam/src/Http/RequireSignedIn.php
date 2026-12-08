<?php

declare(strict_types=1);

/**
 * Lets only signed-in people through. A page request is sent to the sign-in page with the address to come back to; anything else is refused with 401.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Exception\NotSignedIn;
use PHPdot\Iam\Identities\IdentityContext;
use PHPdot\Routing\Router;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final readonly class RequireSignedIn implements MiddlewareInterface
{
    /**
     * @param IdentityContext $context
     * @param ResponseFactoryInterface $responses
     * @param IamConfig $config
     * @param ContainerInterface $container Asked for the router when a redirect is made, and for a tracer when one is bound
     */
    public function __construct(
        private IdentityContext $context,
        private ResponseFactoryInterface $responses,
        private IamConfig $config,
        private ContainerInterface $container,
    ) {}

    /**
     * @throws NotSignedIn When a request other than GET comes without a signed-in person
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->context->current() !== null) {
            return $handler->handle($request);
        }

        $path = $request->getUri()->getPath();
        $tracer = $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        if ($tracer instanceof TracerInterface) {
            $tracer->channel('auth')->info('access.signin_required', ['method' => $request->getMethod(), 'path' => $path]);
        }

        if ($request->getMethod() !== 'GET') {
            throw new NotSignedIn();
        }

        $router = $this->container->get(Router::class);

        if (!$router instanceof Router) {
            throw new RuntimeException('The container did not yield the router.');
        }

        $wanted = SafeReturn::inside($path);

        return $this->responses->createResponse(303)->withHeader(
            'Location',
            $router->url($this->config->signInRoute, [], $wanted === null ? [] : [SafeReturn::PARAMETER => $wanted]),
        );
    }
}
