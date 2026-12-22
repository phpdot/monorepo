<?php

declare(strict_types=1);

/**
 * Serves the exposed routes to the browser as a script: /routes-{hash}.js, named phpdot:routes.
 * The hash is of the content, so the address changes only when the routes do and the script
 * can be cached for good.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Routing\Catalog;

use PHPdot\Routing\Attribute\Routes;
use PHPdot\Routing\Contract\RouteProviderInterface;
use PHPdot\Routing\Exception\RoutingException;
use PHPdot\Routing\Router;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

#[Routes(priority: 900)]
final class RoutesCatalog implements RouteProviderInterface
{
    public const string NAME = 'phpdot:routes';

    private const string PATTERN = 'phpdot_routes_js';

    private string|null $script = null;

    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    public function routes(Router $router): void
    {
        $router->addPattern(self::PATTERN, 'routes-[0-9a-f]{16}\.js');
        $router->addRoute('GET', '/{file:' . self::PATTERN . '}', fn(ServerRequestInterface $request, string $file): ResponseInterface => $this->answer($router, $file))
            ->name(self::NAME)
            ->default('file', fn(): string => $this->file($router));
    }

    /**
     * The script under the address it is asked for. The current address may be kept forever;
     * an older one, from a page opened before the routes changed, gets the current script
     * and is not kept, so that page keeps working and nothing stale is stored.
     */
    private function answer(Router $router, string $file): ResponseInterface
    {
        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/javascript; charset=UTF-8')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', $file === $this->file($router) ? 'public, max-age=31536000, immutable' : 'no-store')
            ->withBody($this->streams->createStream($this->script($router)));
    }

    private function file(Router $router): string
    {
        return 'routes-' . substr(hash('sha256', $this->script($router)), 0, 16) . '.js';
    }

    /**
     * Built once per worker: the routes are fixed from boot until restart.
     */
    private function script(Router $router): string
    {
        if ($this->script !== null) {
            return $this->script;
        }

        $routes = [];

        foreach ($router->exposed() as $name => $url) {
            if ($name !== self::NAME) {
                $routes[$name] = (string) preg_replace('/\{(\w+)(?::[^}]+)?}/', '{$1}', $url);
            }
        }

        ksort($routes);

        $route = file_get_contents(dirname(__DIR__, 2) . '/resources/route.js');

        if ($route === false) {
            throw new RoutingException('The route() script of phpdot/routing cannot be read.');
        }

        return $this->script = 'window.phpdot=window.phpdot||{};window.phpdot.routes='
            . json_encode($routes, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
            . ";\n" . $route;
    }
}
