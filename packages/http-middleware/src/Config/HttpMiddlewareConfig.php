<?php

declare(strict_types=1);

/**
 * The project's choices for the package's middlewares, from config/http-middleware.php.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware\Config;

use PHPdot\Container\Attribute\Config;

#[Config('http-middleware')]
final readonly class HttpMiddlewareConfig
{
    /**
     * @param bool $cspNonce Whether the content security policy allows inline scripts by the request's nonce
     * @param bool $hsts Whether responses tell the browser to keep to https for a year; off where the site is not
     *                   served over https (development)
     * @param string $accessLogChannel The channel the access line is written to
     * @param list<string> $cspForms Where forms may post besides this site: an OAuth provider whose sign-in page a
     *                               form's answer sends the browser to ("https://accounts.example")
     */
    public function __construct(
        public bool $cspNonce = false,
        public bool $hsts = true,
        public string $accessLogChannel = 'http',
        public array $cspForms = [],
    ) {}
}
