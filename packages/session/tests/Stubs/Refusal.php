<?php

declare(strict_types=1);

/**
 * One reason a form was refused, held inside another object.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Session\Tests\Stubs;

use SensitiveParameter;

final readonly class Refusal
{
    public function __construct(
        public string $code,
        public string|null $context,
        #[SensitiveParameter]
        public string $typed = '',
    ) {}
}
