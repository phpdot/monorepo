<?php

declare(strict_types=1);

/**
 * The guard a route or a route group states: the permissions it asks for, a signed-in reader, or public.
 *
 * Each guard is a closure the router runs. It is armed by RouteGuards, the router middleware that
 * also guards every route stating none.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Http;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final readonly class PermissionMiddleware
{
    /**
     * @param list<string> $required The permissions asked for, all of them
     * @param bool $open Whether a guest goes through
     */
    private function __construct(
        private array $required,
        private bool $open,
    ) {}

    /**
     * Only who holds every permission named goes through.
     */
    public static function require(string $permission, string ...$permissions): Closure
    {
        return new self([$permission, ...array_values($permissions)], false)->process(...);
    }

    /**
     * Anyone real goes through, whatever they hold: a page every account has about itself.
     */
    public static function signedIn(): Closure
    {
        return new self([], false)->process(...);
    }

    /**
     * Everyone goes through, the guest included. A route is public only by saying so.
     */
    public static function public(): Closure
    {
        return new self([], true)->process(...);
    }

    /**
     * Whether the router middleware is one of this class's guards.
     */
    public static function made(mixed $middleware): bool
    {
        return $middleware instanceof Closure && new \ReflectionFunction($middleware)->getClosureThis() instanceof self;
    }

    /**
     * @throws RuntimeException When RouteGuards is not a middleware of the router
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $guards = $request->getAttribute(RouteGuards::class);

        if (!$guards instanceof RouteGuards) {
            throw new RuntimeException('A guarded route ran without RouteGuards: register it as a middleware of the router.');
        }

        if ($this->open) {
            return $handler->handle($request);
        }

        $guards->refused($request, $this->required);

        return $handler->handle($request);
    }
}
