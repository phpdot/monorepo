<?php

declare(strict_types=1);

/**
 * The session contract, bound to the request's session: what SessionBridgeMiddleware put in SessionScope.
 * The application overrides it by binding the same id.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

use function PHPdot\Container\scoped;

use PHPdot\Contracts\Session\SessionInterface;
use PHPdot\Session\Exception\SessionException;
use PHPdot\Session\SessionScope;
use Psr\Container\ContainerInterface;

return [
    SessionInterface::class => scoped(static function (ContainerInterface $c): SessionInterface {
        $scope = $c->get(SessionScope::class);

        return $scope instanceof SessionScope
            ? $scope->session()
            : throw new SessionException('The container entry ' . SessionScope::class . ' is not the session scope.');
    }),
];
