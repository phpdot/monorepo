<?php

declare(strict_types=1);

/**
 * Builds Anthropic-shape drivers — `/messages`, `x-api-key`, top-level system.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Ai\Bridge\Anthropic;

use PHPdot\Ai\Bridge\Anthropic\Driver as AnthropicDriver;
use PHPdot\Ai\Config\AiConfig;
use PHPdot\Ai\Contract\DriverFactoryInterface;
use PHPdot\Ai\Registry\LlmShape;
use PHPdot\Ai\Registry\ProviderBlock;
use PHPdot\Ai\Transport\StreamingHttp;

final class Factory implements DriverFactoryInterface
{
    public function shape(): LlmShape
    {
        return LlmShape::ANTHROPIC;
    }

    /**
     * @param ProviderBlock $block The provider as configured
     * @param AiConfig $config The timeouts and the ceiling on one answer
     *
     * @return AnthropicDriver
     */
    public function build(ProviderBlock $block, AiConfig $config): AnthropicDriver
    {
        return new AnthropicDriver(
            new StreamingHttp($config->timeout, $config->connectTimeout),
            $block->baseUrl,
            $block->apiKey,
            $block->version,
            $config->maxTokens,
        );
    }
}
