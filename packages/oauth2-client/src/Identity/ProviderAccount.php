<?php

declare(strict_types=1);

/**
 * Who the provider says the person is.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Identity;

final readonly class ProviderAccount
{
    /**
     * @param string $provider
     * @param string $subject The provider's own permanent name for the account
     * @param string|null $email
     * @param bool $vouched Whether the provider vouches that the email is the person's
     * @param string $name
     * @param string|null $avatar
     */
    public function __construct(
        public string $provider,
        public string $subject,
        public string|null $email,
        public bool $vouched,
        public string $name,
        public string|null $avatar,
    ) {}
}
