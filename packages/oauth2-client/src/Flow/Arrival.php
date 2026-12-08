<?php

declare(strict_types=1);

/**
 * The person came back from the provider: why they were sent, who the provider says they are, and the tokens it handed over.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Flow;

use PHPdot\OAuth2\Client\Identity\ProviderAccount;
use SensitiveParameter;

final readonly class Arrival
{
    /**
     * @param string $purpose
     * @param ProviderAccount $account
     * @param array<string, scalar> $carried What the application asked to have brought back
     * @param TokenSet|null $tokens
     */
    public function __construct(
        public string $purpose,
        public ProviderAccount $account,
        public array $carried,
        #[SensitiveParameter]
        public TokenSet|null $tokens = null,
    ) {}
}
