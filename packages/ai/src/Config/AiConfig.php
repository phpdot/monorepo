<?php

declare(strict_types=1);

/**
 * The `ai` configuration: the providers by name, the one a new conversation starts on, and how long a turn may take.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Ai\Config;

use PHPdot\Ai\Exception\LlmError;
use PHPdot\Container\Attribute\Config;

#[Config('ai')]
final readonly class AiConfig
{
    /**
     * @param string $default The provider a new conversation starts on; empty, the first configured one
     * @param int $timeout Seconds a whole turn may take
     * @param int $connectTimeout Seconds connecting to a provider may take
     * @param int $maxTokens Ceiling on one answer
     * @param array<string, array<string, mixed>> $providers Each provider's block, by name: its wire `driver`, `label`, `baseUrl`, `apiKey`, `models`
     */
    public function __construct(
        public string $default = '',
        public int $timeout = 300,
        public int $connectTimeout = 10,
        public int $maxTokens = 8192,
        public array $providers = [],
    ) {
        if ($timeout < 1 || $connectTimeout < 1 || $connectTimeout > $timeout || $maxTokens < 1) {
            throw new LlmError('config/ai.php: timeout, connectTimeout and maxTokens are at least 1, and connecting never outlasts the turn.');
        }
    }
}
