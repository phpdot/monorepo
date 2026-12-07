<?php

declare(strict_types=1);

namespace PHPdot\Container\Tests\Fixtures\Attribute;

use PHPdot\Container\Attribute\Scoped;

#[Scoped(inherit: true)]
final class InheritedScopedFixture {}
