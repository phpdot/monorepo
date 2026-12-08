<?php

declare(strict_types=1);

/**
 * Holds the request's session where container-resolved services can reach it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session;

use PHPdot\Container\Attribute\Scoped;
use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Session\Exception\SessionException;

#[Scoped(inherit: true)]
final class SessionScope
{
    private SessionInterface|null $session = null;

    public function set(SessionInterface $session): void
    {
        $this->session = $session;
    }

    /**
     * @throws SessionException When no session has been set for this request.
     */
    public function session(): SessionInterface
    {
        return $this->session ?? throw new SessionException(
            'No session in scope: SessionBridgeMiddleware must run after SessionMiddleware.',
        );
    }

    public function current(): SessionInterface|null
    {
        return $this->session;
    }
}
