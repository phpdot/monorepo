<?php

declare(strict_types=1);

/**
 * The #[ServerListener] routes the package scan found, written into the generated definitions.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Package;

use PHPdot\Contracts\Server\ServerListenersInterface;

final readonly class ServerListeners implements ServerListenersInterface
{
    /**
     * @param array<string, list<string>> $routes event class => listener classes
     */
    public function __construct(
        private array $routes,
    ) {}

    /**
     * @inheritDoc
     */
    public function routes(): array
    {
        return $this->routes;
    }
}
