<?php

declare(strict_types=1);

/**
 * Has nothing to call.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc\Tests\Support\Invalid\NotCallable;

use PHPdot\Cdc\Attribute\OnChange;

#[OnChange('public.posts')]
final readonly class HasNoInvoke {}
