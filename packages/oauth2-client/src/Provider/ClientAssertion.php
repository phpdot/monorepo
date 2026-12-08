<?php

declare(strict_types=1);

/**
 * For a provider whose client secret is not a fixed text but a short-lived token the client signs itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Provider;

use PHPdot\Contracts\Security\Secret;
use SensitiveParameter;

final readonly class ClientAssertion
{
    /**
     * @param Secret $key The private key that signs: PEM for RS256 and ES256, base64 of the secret key for EdDSA
     * @param string $keyId
     * @param string $algorithm RS256, ES256 or EdDSA
     * @param string $issuer Who signs, as the provider knows them
     * @param string $audience Who the assertion is for, as the provider documents it
     * @param int $seconds How long one assertion is good for
     */
    public function __construct(
        #[SensitiveParameter]
        public Secret $key,
        public string $keyId,
        public string $algorithm,
        public string $issuer,
        public string $audience,
        public int $seconds = 300,
    ) {}
}
