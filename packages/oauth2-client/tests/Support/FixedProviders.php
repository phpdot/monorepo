<?php

declare(strict_types=1);

/**
 * A provider repository holding the definitions it was given.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Support;

use PHPdot\OAuth2\Client\Contract\ProviderRepositoryInterface;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;

final readonly class FixedProviders implements ProviderRepositoryInterface
{
    /**
     * @var array<string, ProviderDefinition>
     */
    private array $known;

    public function __construct(ProviderDefinition ...$definitions)
    {
        $known = [];

        foreach ($definitions as $definition) {
            $known[$definition->code] = $definition;
        }

        $this->known = $known;
    }

    public function find(string $code): ProviderDefinition|null
    {
        return $this->known[$code] ?? null;
    }
}
