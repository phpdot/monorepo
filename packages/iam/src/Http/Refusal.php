<?php

declare(strict_types=1);

/**
 * What a guard answers when it does not let a request through.
 *
 * Someone who is nobody is sent to the sign-in page with the address to come back to, when a
 * browser asks for a page: a GET whose Accept prefers HTML. Anything else — an API read, an Ajax
 * call, any other method — is refused with 401. Someone who is signed in and lacks the grant is refused
 * with 403 and never sent to a sign-in page they are already past.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\Exception\AuthorizationDeniedException;
use PHPdot\Iam\Exception\NotSignedIn;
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
     * @param ContainerInterface $container Asked for the router when a redirect is made, and for a tracer when one is bound
     */
    public function __construct(
        private ResponseFactoryInterface $responses,
        private IamConfig $config,
        private ContainerInterface $container,
    ) {}

    /**
     * @throws NotSignedIn When the request is not a browser asking for a page: any method but GET, or a GET whose Accept does not prefer HTML
     */
    public function unauthenticated(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        $this->tracer()?->channel('security')->info('access.signin_required', ['method' => $request->getMethod(), 'path' => $path]);

        if ($request->getMethod() !== 'GET' || !self::prefersHtml($request->getHeaderLine('Accept'))) {
            throw new NotSignedIn();
        }

        $router = $this->router();
        $wanted = SafeReturn::inside($path);

        return $this->responses->createResponse(303)->withHeader(
            'Location',
            $router->url($this->config->signInRoute, [], $wanted === null ? [] : [SafeReturn::PARAMETER => $wanted]),
        );
    }

    /**
     * Someone signed in at a door meant for the guest: sent to the home route.
     */
    public function signedIn(): ResponseInterface
    {
        return $this->responses->createResponse(303)->withHeader('Location', $this->router()->url($this->config->homeRoute));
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

    /**
     * Whether the media type the client wants most is HTML. A missing header and a bare wildcard are not.
     */
    private static function prefersHtml(string $accept): bool
    {
        $best = '';
        $weight = 0.0;

        foreach (explode(',', $accept) as $range) {
            $parts = array_map(trim(...), explode(';', $range));
            $type = strtolower($parts[0]);
            $q = 1.0;

            foreach (array_slice($parts, 1) as $parameter) {
                if (preg_match('/^q=([0-9.]+)$/i', $parameter, $found) === 1) {
                    $q = (float) $found[1];
                }
            }

            if ($type !== '' && $q > $weight) {
                $best = $type;
                $weight = $q;
            }
        }

        return $best === 'text/html' || $best === 'application/xhtml+xml';
    }

    private function router(): Router
    {
        $router = $this->container->get(Router::class);

        if (!$router instanceof Router) {
            throw new RuntimeException('The container did not yield the router.');
        }

        return $router;
    }

    private function tracer(): TracerInterface|null
    {
        $tracer = $this->container->has(TracerInterface::class) ? $this->container->get(TracerInterface::class) : null;

        return $tracer instanceof TracerInterface ? $tracer : null;
    }
}
