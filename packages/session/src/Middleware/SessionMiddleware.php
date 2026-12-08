<?php

declare(strict_types=1);

/**
 * PSR-15 middleware that manages the session lifecycle.
 *
 * 1. Reads the session cookie from the request
 * 2. Starts or resumes the session via SessionManager
 * 3. Attaches the Session to the request as an attribute
 * 4. Processes the request through the pipeline
 * 5. Saves the session and attaches the Set-Cookie header
 *
 * A session born on this request (no cookie came in, or its id is not the
 * cookie's) that holds no data, no flash and no token is neither saved nor
 * sent: a visitor who never needs a session leaves nothing in the store.
 * When that empty session replaces one destroyed on this request, as after
 * a sign-out, the client's cookie is expired, since it names nothing now.
 *
 * Session state commits only when the handler produces a response. When it
 * throws, no Set-Cookie header can reach the client, so destroying the old id
 * or saving under a regenerated one would silently log the user out — the
 * exception path therefore leaves stored session state and the client's
 * cookie exactly as they were (a failed request is atomic, in-request writes
 * included).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Middleware;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Session\Exception\SessionExpiredException;
use PHPdot\Session\SessionManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Scoped]
final class SessionMiddleware implements MiddlewareInterface
{
    /**
     * Request attribute name where the Session is stored.
     */
    public const string ATTRIBUTE = 'session';

    /**
     * PSR-15 middleware that loads the session and writes the cookie around the request.
     *
     * @param SessionManager $manager
     */
    public function __construct(
        private readonly SessionManager $manager,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cookieId = $this->readCookie($request);

        try {
            $session = $this->manager->start($cookieId);
        } catch (SessionExpiredException) {
            $session = $this->manager->start(null);
        }

        $previousId = $cookieId;

        $request = $request->withAttribute(self::ATTRIBUTE, $session);

        $response = $handler->handle($request);

        $cleared = $session->isDestroyed() && $previousId !== null;

        if ($cleared) {
            $this->manager->destroy($previousId);
        }

        if ($session->id() !== $previousId && $session->isEmpty()) {
            return $cleared
                ? $response->withAddedHeader('Set-Cookie', $this->manager->expireCookieHeader())
                : $response;
        }

        $this->manager->save($session);

        return $response->withAddedHeader(
            'Set-Cookie',
            $this->manager->cookieHeader($session),
        );
    }

    /**
     * Read the session cookie value from the request.
     *
     * @param ServerRequestInterface $request
     *
     * @return ?string
     */
    private function readCookie(ServerRequestInterface $request): null|string
    {
        $cookies = $request->getCookieParams();
        $name = $this->manager->getConfig()->name;

        if (!isset($cookies[$name])) {
            return null;
        }

        $value = $cookies[$name];

        if (!\is_string($value)) {
            return null;
        }

        return $value;
    }
}
