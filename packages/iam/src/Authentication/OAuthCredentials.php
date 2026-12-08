<?php

declare(strict_types=1);

/**
 * An account an identity provider has proven: which provider, and who it says this is. Build
 * it only from an answer the provider signed and the application verified — the engine takes
 * it as proven and does not throttle it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\Authentication;

use PHPdot\Iam\Authentication\Contract\CredentialsInterface;
use PHPdot\Iam\Authentication\Contract\ProvenElsewhereInterface;

final readonly class OAuthCredentials implements CredentialsInterface, ProvenElsewhereInterface
{
    /**
     * @param string $provider The provider's code, as the application names it
     * @param string $subject The provider's own name for the account
     */
    public function __construct(
        public string $provider,
        public string $subject,
    ) {}
}
