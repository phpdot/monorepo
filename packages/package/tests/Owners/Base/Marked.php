<?php

declare(strict_types=1);

namespace PHPdot\Package\Tests\Owners\Base;

use Attribute;

/**
 * A mark one package puts on its classes for another package to find.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Marked {}
