<?php

declare(strict_types=1);

/**
 * What a guard answers when it does not let a request through.
 *
 * Someone who is nobody is refused with NotSignedIn (401), whatever they asked for: whether a page
 * sends them to a sign-in page, and where they go after it, is the application's. Someone who is
 * signed in and lacks the grant is refused with 403; someone signed in at a door meant for the
 * guest is sent where the application says (SignedInPlaceInterface), else to the home route.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Exception\AuthorizationDeniedException;
use PHPdot\Iam\Exception\NotSignedIn;
use PHPdot\Iam\Http\Contract\SignedInPlaceInterface;
use PHPdot\Routing\Router;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final readonly class Refusal
{
    /**
     * @param ResponseFactoryInterface $responses
     * @param IamConfig $config
     * @param ContainerInterface $container Asked where someone signed in goes when the application says, for the router when they are sent home, and for a tracer when one is bound
     */
    public function __construct(
        private ResponseFactoryInterface $responses,
        private IamConfig $config,
        private ContainerInterface $container,
    ) {}

    /**
     * Says that nobody is signed in, and nothing more: where a page sends the guest is the application's to decide.
     *
     * @throws NotSignedIn Always
     */
    public function unauthenticated(ServerRequestInterface $request): never
    {
        $this->tracer()?->channel('security')->info('access.signin_required', ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath()]);

        throw new NotSignedIn();
    }

    /**
     * Someone signed in at a door meant for the guest: sent where the application says, else to the home route.
     */
    public function signedIn(ServerRequestInterface $request): ResponseInterface
    {
        $place = $this->places()?->place($request->getQueryParams());

        return $this->responses->createResponse(303)->withHeader('Location', $place ?? $this->router()->url($this->config->homeRoute));
    }

    /**
     * @param list<string> $required The permissions the route asks for
     *
     * @throws AuthorizationDeniedException Always
     */
    public function denied(ServerRequestInterface $request, array $required): never
    {
        $path = $request->getUri()->getPath();

        $this->tracer()?->channel('security')->notice('access.denied', ['method' => $request->getMethod(), 'path' => $path, 'required' => $required]);

        throw AuthorizationDeniedException::denied($request->getMethod() . ' ' . $path);
    }

    private function router(): Router
    {
        $router = $this->container->get(Router::class);

        if (!$router instanceof Router) {
            throw new RuntimeException('The container did not yield the router.');
        }

        return $router;
    }

    private function places(): SignedInPlaceInterface|null
    {
        $places = $this->container->has(SignedInPlaceInterface::class) ? $this->container->get(SignedInPlaceInterface::class) : null;

        return $places instanceof SignedInPlaceInterface ? $places : null;
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }
}
