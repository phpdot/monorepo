<?php

declare(strict_types=1);

/**
 * A ceiling per client on the paths that cost something and ask for nothing first. The longest
 * configured prefix of the request's path is its limit; a request over it is refused by
 * throwing, and the error handler answers 429.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\RateLimit\Http;

use PHPdot\RateLimit\ClientKey;
use PHPdot\RateLimit\Config\RateLimitConfig;
use PHPdot\RateLimit\Exception\TooManyRequests;
use PHPdot\RateLimit\RateLimiter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class RateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(
        private RateLimiter $limiter,
        private RateLimitConfig $config,
    ) {}

    /**
     * @throws TooManyRequests When the client is over the limit of the request's path
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = '/' . implode('/', array_filter(explode('/', $request->getUri()->getPath()), static fn(string $part): bool => $part !== ''));
        $limited = null;

        foreach ($this->config->paths as $prefix => $limit) {
            if (self::under($path, $prefix) && ($limited === null || strlen($prefix) > strlen($limited))) {
                $limited = $prefix;
            }
        }

        if ($limited !== null) {
            $limit = $this->config->paths[$limited];
            $name = 'path:' . $limited . ':' . hash('sha256', ClientKey::of(self::address($request)));

            if (!$this->limiter->spend($name, $limit['most'], $limit['seconds'])) {
                throw new TooManyRequests(max(1, $this->limiter->left($name)));
            }
        }

        return $handler->handle($request);
    }

    /**
     * Whether the path is the prefix or lies under it: '/oauth' and '/oauth/' both cover
     * '/oauth/start', and neither covers '/oauthx'.
     */
    private static function under(string $path, string $prefix): bool
    {
        $prefix = rtrim($prefix, '/');

        return $prefix === '' || $path === $prefix || str_starts_with($path, $prefix . '/');
    }

    /**
     * The client's address: the one the request resolved behind its trusted proxies when it
     * can say so, the connected peer's otherwise.
     */
    private static function address(ServerRequestInterface $request): string
    {
        if (method_exists($request, 'ip')) {
            $ip = $request->ip();

            if (is_string($ip) && $ip !== '') {
                return $ip;
            }
        }

        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? '';

        return is_string($remote) ? $remote : '';
    }
}
