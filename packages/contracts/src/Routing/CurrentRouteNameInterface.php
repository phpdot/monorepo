<?php

declare(strict_types=1);

/**
 * The name of the route the current request matched, for what runs outside the router (the access log): a request
 * attribute set by the router is never seen by the middleware that wraps it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Contracts\Routing;

interface CurrentRouteNameInterface
{
    /**
     * The matched route's name (`app:module.action`); null before a match, or when nothing matched.
     */
    public function name(): string|null;
}
