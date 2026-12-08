<?php

declare(strict_types=1);

/**
 * One account at an identity provider that signs an identity in.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInLinks;

final readonly class SignInLink
{
    /**
     * @param string $provider The provider's code, as the application names it
     * @param string $subject Who the provider says this is; the only thing that identifies the account
     * @param string|null $email The address the provider gave when the link was made; it identifies nobody
     * @param string $name
     * @param string|null $avatar
     * @param int $addedAt Unix time
     * @param int|null $usedAt Unix time it last signed in; null when it never did
     */
    public function __construct(
        public string $provider,
        public string $subject,
        public string|null $email,
        public string $name,
        public string|null $avatar,
        public int $addedAt,
        public int|null $usedAt,
    ) {}
}
