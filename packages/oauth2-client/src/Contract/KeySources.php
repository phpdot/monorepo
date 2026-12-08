<?php

declare(strict_types=1);

/**
 * Finds the keys that verify a provider's ID tokens.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Contract;

use PHPdot\Jwt\Contract\KeySource;
use PHPdot\OAuth2\Client\Provider\ProviderDefinition;

interface KeySources
{
    public function of(ProviderDefinition $provider): KeySource;
}
