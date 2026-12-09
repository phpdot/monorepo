<?php

declare(strict_types=1);

/**
 * Where provider definitions come from: configuration by default, or wherever the application keeps them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Contract;

use PHPdot\OAuth2\Client\Provider\ProviderDefinition;

interface ProviderRepositoryInterface
{
    /**
     * The provider known by this code, or null when there is none or it is switched off.
     */
    public function find(string $code): ProviderDefinition|null;
}
