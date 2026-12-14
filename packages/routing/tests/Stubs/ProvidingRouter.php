<?php

declare(strict_types=1);

/**
 * A router that knows one more kind of route: it records every provider it was handed before mounting it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Tests\Stubs;

use Override;
use PHPdot\Routing\Contract\RouteProviderInterface;
use PHPdot\Routing\Router;

final class ProvidingRouter extends Router
{
    /**
     * @var list<class-string>
     */
    public array $provided = [];

    #[Override]
    public function provide(RouteProviderInterface $provider): void
    {
        $this->provided[] = $provider::class;
        parent::provide($provider);
    }
}
