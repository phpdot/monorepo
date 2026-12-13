<?php

declare(strict_types=1);

/**
 * A form as a page flashes it back after a refusal: an address, a secret, a choice, and a note inside.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Stubs;

use SensitiveParameter;

final readonly class RefusedSignIn
{
    /**
     * @param list<Refusal> $refusals
     */
    public function __construct(
        public string $email,
        #[SensitiveParameter]
        public string $password,
        public bool $remember,
        public Tone $tone,
        public array $refusals,
    ) {}
}
