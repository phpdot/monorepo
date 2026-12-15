<?php

declare(strict_types=1);

/**
 * The access log, which names the matched route when a router answers CurrentRouteNameInterface, and the security
 * headers as config/http-middleware.php chooses them. The project places them in its own pipeline.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\HttpMiddleware;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Contracts\Routing\CurrentRouteNameInterface;
use PHPdot\HttpMiddleware\Config\HttpMiddlewareConfig;
use PHPdot\HttpMiddleware\Exception\HttpMiddlewareException;
use PHPdot\HttpMiddleware\Security\Csp;
use PHPdot\HttpMiddleware\Security\Headers;
use PHPdot\HttpMiddleware\Security\SecurityHeaders;
use Psr\Container\ContainerInterface;

#[Definitions]
final class HttpMiddlewareDefinitions implements DefinitionsProviderInterface
{
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $middleware = $config->dto('http-middleware', HttpMiddlewareConfig::class);

        /**
         * A form source the policy cannot carry stops the boot, not every request.
         */
        new Csp()->forms(...$middleware->cspForms);

        return [
            AccessLogMiddleware::class => singleton(static function (ContainerInterface $c) use ($middleware): AccessLogMiddleware {
                $tracer = $c->get(TracerInterface::class);

                if (!$tracer instanceof TracerInterface) {
                    throw new HttpMiddlewareException('The container did not yield a tracer for the access log.');
                }

                return new AccessLogMiddleware(
                    tracer: $tracer,
                    channel: $middleware->accessLogChannel,
                    route: static function () use ($c): string|null {
                        if (!$c->has(CurrentRouteNameInterface::class)) {
                            return null;
                        }

                        $current = $c->get(CurrentRouteNameInterface::class);

                        return $current instanceof CurrentRouteNameInterface ? $current->name() : null;
                    },
                );
            }),
            SecurityHeaders::class => singleton(static fn(ContainerInterface $c): SecurityHeaders => new SecurityHeaders(
                static function (Headers $headers) use ($middleware): void {
                    if ($middleware->cspNonce || $middleware->cspForms !== []) {
                        $headers->csp(static fn(Csp $csp): Csp => $csp->nonce($middleware->cspNonce)->forms(...$middleware->cspForms));
                    }

                    if (!$middleware->hsts) {
                        $headers->hsts(false);
                    }
                },
                $c,
            )),
        ];
    }
}
