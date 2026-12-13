<?php

declare(strict_types=1);

/**
 * The exception handler: the detail page in development, the production page config/error-handler.php names
 * elsewhere, problem+json for a JSON request.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\ErrorHandler;

use LogicException;

use function PHPdot\Container\singleton;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\ErrorHandler\Config\ErrorHandlerConfig;
use PHPdot\ErrorHandler\Contract\RendererInterface;
use PHPdot\ErrorHandler\Renderer\HtmlDevRenderer;
use PHPdot\ErrorHandler\Renderer\HtmlProdRenderer;
use PHPdot\ErrorHandler\Renderer\JsonRenderer;
use PHPdot\Template\TemplateRenderer;
use Psr\Container\ContainerInterface;

#[Definitions]
final class ErrorHandlerDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws LogicException When the template page is named and phpdot/template is not installed
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        $page = $config->dto('error-handler', ErrorHandlerConfig::class)->page;
        $environment = $config->environment();

        if ($page === 'template' && !class_exists(TemplateRenderer::class)) {
            throw new LogicException("config/error-handler.php names the 'template' page, which phpdot/template renders; install it or name 'plain'.");
        }

        return [
            ExceptionHandler::class => singleton(static function (ContainerInterface $c) use ($page, $environment): ExceptionHandler {
                $production = $page === 'template' ? $c->get(TemplateRenderer::class) : new HtmlProdRenderer();
                $tracer = $c->has(TracerInterface::class) ? $c->get(TracerInterface::class) : null;

                if (!$production instanceof RendererInterface) {
                    throw new LogicException('The container did not yield the template page as an error renderer.');
                }

                return new ExceptionHandler(
                    environment: $environment,
                    devRenderer: new HtmlDevRenderer(),
                    prodRenderer: $production,
                    jsonRenderer: new JsonRenderer(),
                    tracer: $tracer instanceof TracerInterface ? $tracer : null,
                );
            }),
        ];
    }
}
